<?php

namespace App\Filament\Admin\Resources\DeskUndos\Tables;

use App\Enums\DeskUndoKind;
use App\Models\DeskUndo;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only list of what the Desk Undo screen undid, shared by the club-wide
 * Desk undos list and a member's Desk undos tab (which leaves out the member
 * column). Rows are written only by DeskUndoService (see DeskUndoPolicy).
 */
class DeskUndosTable
{
    public static function configure(Table $table, bool $showMember = true): Table
    {
        $methods = PaymentMethod::query()->pluck('label', 'code')->all();

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('member.username')
                    ->label('Member')
                    ->searchable()
                    ->visible($showMember),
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
                    ->placeholder(__('—'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reason')
                    ->wrap(),
                // A voided check-in's refund, notes and method fixes move
                // here from the deleted visit (they leave the member's
                // other tabs, which list them by visit).
                // Payment method and this are hidden by default so the
                // reason and approver fit without scrolling sideways; the
                // column toggle brings them back.
                TextColumn::make('kept')
                    ->label('Kept with it')
                    ->state(fn (DeskUndo $record): ?string => $record->kind === DeskUndoKind::CheckIn ? $record->keptSummary() : null)
                    ->placeholder(__('—'))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('undoneBy.name')
                    ->label('Undone by'),
                TextColumn::make('approvedBy.name')
                    ->label('Approved by')
                    ->placeholder(__('—')),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label('Undid')
                    ->options(DeskUndoKind::class),
                SelectFilter::make('undone_by')
                    ->label('Undone by')
                    ->relationship('undoneBy', 'name'),
                TernaryFilter::make('approved')
                    ->label('Approved with a desk PIN')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('approved_by'),
                        false: fn (Builder $query): Builder => $query->whereNull('approved_by'),
                    ),
                Filter::make('undone')
                    ->schema([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['from'] ?? null) {
                            $indicators[] = __('From :date', ['date' => Carbon::parse($data['from'])->isoFormat('ll')]);
                        }
                        if ($data['until'] ?? null) {
                            $indicators[] = __('Until :date', ['date' => Carbon::parse($data['until'])->isoFormat('ll')]);
                        }

                        return $indicators;
                    }),
            ])
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
