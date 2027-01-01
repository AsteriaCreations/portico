<?php

namespace App\Filament\Admin\Resources\RegisterShifts\Tables;

use App\Models\RegisterShift;
use App\Services\RegisterShiftService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RegisterShiftsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('register.name')
                    ->label('Register')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('openedBy.name')
                    ->label('Opened by'),
                TextColumn::make('created_at')
                    ->label('Opened at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('opening_count')
                    ->label('Opening count')
                    ->money(),
                TextColumn::make('closedBy.name')
                    ->label('Closed by')
                    ->placeholder(__('—'))
                    ->toggleable(),
                TextColumn::make('closed_at')
                    ->label('Closed at')
                    ->dateTime()
                    ->placeholder(__('— still open'))
                    ->sortable(),
                TextColumn::make('closing_count')
                    ->label('Closing count')
                    ->money()
                    ->placeholder(__('—'))
                    ->toggleable(),
                TextColumn::make('drops_total')
                    ->label('Drops')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->totalDrops($record))
                    ->money(),
                TextColumn::make('event_revenue')
                    ->label('Event')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['event'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                // Every method, like the other revenue columns. Its cash part
                // went into each event's prepay envelope, not this box.
                TextColumn::make('prepay_revenue')
                    ->label('Prepaid (later events)')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['prepay'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('subscription_revenue')
                    ->label('Subscription')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['subscription'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('rental_revenue')
                    ->label('Rental')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['rental'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('auction_revenue')
                    ->label('Auction')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['auction'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('other_revenue')
                    ->label('Other')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->revenueBreakdown($record)['other'])
                    ->money()
                    ->toggleable(isToggledHiddenByDefault: true),
                // Clicking the figure peeks at the math behind it.
                TextColumn::make('variance')
                    ->state(fn (RegisterShift $record) => app(RegisterShiftService::class)->variance($record))
                    ->tooltip(__('Show the math'))
                    ->action(
                        Action::make('varianceMath')
                            ->modalHeading(__('How this variance was worked out'))
                            ->modalContent(fn (RegisterShift $record) => view('filament.admin.register-variance-math', [
                                'math' => app(RegisterShiftService::class)->varianceMathCents($record),
                            ]))
                            ->modalWidth('md')
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel(__('Close'))
                    )
                    ->money()
                    ->placeholder(__('— open'))
                    ->color(fn (?float $state) => match (true) {
                        $state === null => 'gray',
                        $state == 0.0 => 'success',
                        $state > 0 => 'warning',
                        default => 'danger',
                    })
                    // A shape as well as the colour: balanced, over, short.
                    ->icon(fn (?float $state): ?Heroicon => match (true) {
                        $state === null => null,
                        $state == 0.0 => Heroicon::CheckCircle,
                        $state > 0 => Heroicon::ArrowUpCircle,
                        default => Heroicon::ArrowDownCircle,
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultPaginationPageOption(25);
    }
}
