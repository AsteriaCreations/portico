<?php

namespace App\Filament\Admin\Resources\Events\RelationManagers;

use App\Enums\EntryCoverageSource;
use App\Filament\Concerns\PicksPriceBand;
use App\Filament\Concerns\ReadOnlyWhenEventArchived;
use App\Filament\Concerns\RemovesVisits;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\Attendance;
use App\Models\AttendanceAddOn;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Services\PricingService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

class AttendanceRelationManager extends RelationManager
{
    use PicksPriceBand;
    use ReadOnlyWhenEventArchived;
    use RemovesVisits;
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'attendance';

    /**
     * The edit form. Fee/coverage columns are price snapshots — shown for
     * reference but locked, since they should only ever be set by the
     * pricing service at check-in, not hand-edited afterward.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('member_id')
                    ->label('Member')
                    ->relationship('member', 'username')
                    ->disabled(),
                DateTimePicker::make('checked_in_at')
                    ->required(),
                DateTimePicker::make('departed_at')
                    ->label('Departed at')
                    ->after('checked_in_at')
                    ->helperText(__('Usually recorded on Active Patrons. Correct it here if a departure was missed: a workday voucher depends on it.')),
                TextInput::make('entry_fee')->numeric()->prefix('$')->disabled(),
                TextInput::make('entry_coverage')->numeric()->prefix('$')->disabled(),
                Select::make('entry_covered_by')->options(EntryCoverageSource::class)->disabled(),
                // Locked: what a visit was charged only changes through the
                // audited "Convert entry to subscription" desk action
                // (EntryCorrectionService) -- a hand edit here silently
                // rewrote the register shift's expected cash.
                TextInput::make('amount_paid')
                    ->label('Amount paid')
                    ->numeric()
                    ->prefix('$')
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(__('Locked. Payment changes go through an audited correction at the Check-In Desk.')),
                Select::make('payment_method')
                    ->options(PaymentMethod::options())
                    ->disabled()
                    ->dehydrated(false),
                TextInput::make('on_behalf_note')
                    ->maxLength(120),
                Textarea::make('notes')
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('checked_in_at', 'desc')
            ->columns([
                TextColumn::make('member.username')
                    ->label('Member')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('checked_in_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('departed_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('entry_fee')->money()->sortable(),
                TextColumn::make('entry_coverage')->money()->sortable(),
                TextColumn::make('entry_covered_by')->badge(),
                TextColumn::make('discount.name')
                    ->label(__('Discount'))
                    ->description(fn (Attendance $record): ?string => $record->discount ? MembershipSetting::formatMoney((float) $record->discount->amount) : null)
                    ->toggleable(),
                TextColumn::make('amount_paid')->money()->sortable(),
                TextColumn::make('payment_method')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('checkedInBy.name')
                    ->label('Checked in by')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('compReason.name')
                    ->label(__('Comp reason'))
                    ->toggleable(isToggledHiddenByDefault: true),
                // Set when a login needed a Manager's desk PIN for the comp
                // (DeskApprovalService); blank for every other comp.
                TextColumn::make('compApprovedBy.name')
                    ->label(__('Comp approved by'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Check in')
                    ->schema([
                        Select::make('member_id')
                            ->label('Member')
                            ->live()
                            ->relationship('member', 'username')
                            ->getOptionLabelFromRecordUsing(fn (Member $record) => Member::pickerLabel($record))
                            ->searchable(Member::searchableColumns())
                            ->preload()
                            ->unique(
                                table: 'attendance',
                                column: 'member_id',
                                modifyRuleUsing: fn (Unique $rule) => $rule->where('event_id', $this->getOwnerRecord()->id),
                            )
                            ->required(),
                        static::priceBandField(fn () => $this->getOwnerRecord(), fn (Get $get) => Member::find($get('member_id'))),
                        DateTimePicker::make('checked_in_at')
                            ->default(now())
                            ->required(),
                        TextInput::make('payment_method')
                            ->maxLength(30),
                        TextInput::make('on_behalf_note')
                            ->maxLength(120),
                        Textarea::make('notes')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ])
                    ->mutateFormDataUsing(function (array $data): array {
                        $member = Member::findOrFail($data['member_id']);
                        $band = static::resolvePriceBand($this->getOwnerRecord(), $member, $data['price_band_id'] ?? null);
                        $breakdown = app(PricingService::class)->price($member, $this->getOwnerRecord(), $band);

                        return [
                            ...$data,
                            'checked_in_by' => auth()->id(),
                            ...$breakdown->toAttendanceAttributes(),
                        ];
                    })
                    // toAttendanceAttributes() above only covers entry --
                    // each subscribable add-on's line (Pool, at launch) is
                    // its own attendance_add_ons row, same as
                    // CheckIn::checkInAction()'s own transaction.
                    ->after(function (Attendance $record): void {
                        $breakdown = app(PricingService::class)->price($record->member, $this->getOwnerRecord(), $record->priceBand);

                        foreach ($breakdown->addOnAttendanceRows() as $row) {
                            AttendanceAddOn::create(['attendance_id' => $record->id, ...$row]);
                        }
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                $this->removeVisitAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    $this->deleteUnpaidVisitsBulkAction(),
                ]),
            ]);
    }
}
