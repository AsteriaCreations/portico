<?php

namespace App\Filament\Admin\Resources\Events\RelationManagers;

use App\Enums\AuctionLotKind;
use App\Filament\Concerns\ReadOnlyWhenEventArchived;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\AuctionLot;
use App\Models\Event;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Unique;

/**
 * What an event's auction offers (Manager+, AuctionLotPolicy). Winners are
 * recorded and paid for on the Auction page (run-auction, Door+), never
 * here; a lot with a winner can't be deleted and a paid one can't be
 * edited. Shown on any event marked as having an auction, and on any event
 * that already has lots, even with the flag off, so the record never goes
 * missing.
 */
class AuctionLotsRelationManager extends RelationManager
{
    use ReadOnlyWhenEventArchived;
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'auctionLots';

    protected static ?string $title = 'Auction lots';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return parent::canViewForRecord($ownerRecord, $pageClass)
            && $ownerRecord instanceof Event
            && ($ownerRecord->has_auction || $ownerRecord->auctionLots()->exists());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('lot_number')
                    ->label(__('Lot number'))
                    ->integer()
                    ->minValue(1)
                    ->maxValue(65535)
                    ->required()
                    ->default(fn (): int => (int) $this->getOwnerRecord()->auctionLots()->max('lot_number') + 1)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('event_id', $this->getOwnerRecord()->getKey()))
                    ->validationMessages(['unique' => __('This event already has a lot with that number.')]),
                TextInput::make('title')
                    ->label(__('What it is'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('donor')
                    ->label(__('Donated by'))
                    ->maxLength(255),
                Radio::make('kind')
                    ->label(__('Sold at'))
                    ->options(collect(AuctionLotKind::cases())->mapWithKeys(fn (AuctionLotKind $kind): array => [$kind->value => $kind->label()])->all())
                    ->default(AuctionLotKind::Silent->value)
                    ->inline()
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('lot_number')
            ->columns([
                TextColumn::make('lot_number')
                    ->label(__('Lot'))
                    ->sortable(),
                TextColumn::make('title')
                    ->label(__('What it is'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('kind')
                    ->label(__('Sold at'))
                    ->formatStateUsing(fn (AuctionLotKind $state): string => $state->label()),
                TextColumn::make('donor')
                    ->label(__('Donated by'))
                    ->placeholder(__('—'))
                    ->toggleable(),
                TextColumn::make('winner')
                    ->label(__('Winner'))
                    ->state(fn (AuctionLot $record): ?string => $record->winner
                        ? __('#:number :name', ['number' => $record->winner->member_number, 'name' => $record->winner->displayName()])
                        : null)
                    ->placeholder(__('—')),
                TextColumn::make('winning_bid')
                    ->label(__('Winning bid'))
                    ->money()
                    ->placeholder(__('—')),
                IconColumn::make('paid')
                    ->label(__('Paid'))
                    ->boolean()
                    ->state(fn (AuctionLot $record): bool => $record->isPaid())
                    ->tooltip(fn (bool $state): string => $state ? __('Paid') : __('Not paid')),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('winner'))
            ->headerActions([
                CreateAction::make()
                    ->label(__('Add lot'))
                    ->authorize(fn (): bool => Gate::allows('create', AuctionLot::class) && $this->getOwnerRecord()->has_auction),
                Action::make('bidSheets')
                    ->label(__('Print bid sheets'))
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->visible(fn (): bool => Gate::allows('run-auction') && $this->getOwnerRecord()->has_auction)
                    ->url(fn (): string => route('auction-bid-sheets', $this->getOwnerRecord()), shouldOpenInNewTab: true),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
