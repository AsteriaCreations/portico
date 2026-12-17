<?php

namespace App\Filament\Admin\Resources\Events\RelationManagers;

use App\Filament\Concerns\PicksPriceBand;
use App\Filament\Concerns\ReadOnlyWhenEventArchived;
use App\Filament\Concerns\RemovesVisits;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\Attendance;
use App\Models\AttendanceAddOn;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Services\AdmissionPolicy;
use App\Services\CapacityService;
use App\Services\Concerns\PrunesUploadedFiles;
use App\Services\PrepayCashService;
use App\Services\PrepayListImporter;
use App\Services\PricingService;
use App\Support\Cents;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * The club's external-payment prepay list for a specific event (matching a
 * Venmo/PayPal/etc. payment to a member ahead of the night) — distinct from
 * the general Attendance tab, which covers same-night arrivals. Every row
 * here is a prepay by definition (checked_in_at is always null); no
 * checked_in_at field on this form at all. See
 * docs/BLUEPRINT.md "Prepay events".
 */
class PrepayListRelationManager extends RelationManager
{
    use PicksPriceBand;
    use PrunesUploadedFiles;
    use ReadOnlyWhenEventArchived;
    use RemovesVisits;
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'attendance';

    protected static ?string $title = 'Prepay list';

    // No dedicated Policy exists for this relation manager (it manages
    // Attendance rows, not a standalone resource) -- Filament's own
    // canViewForRecord() hook is the equivalent single gate point, same
    // shape as every other round's Policy::viewAny() override.
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return parent::canViewForRecord($ownerRecord, $pageClass) && MembershipSetting::current()->prepay_enabled;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('member_id')
                    ->label('Member')
                    ->relationship('member', 'username')
                    ->disabled(),
                // Locked: see AttendanceRelationManager. The amount is still
                // set when the prepay is added (amount_override).
                TextInput::make('amount_paid')
                    ->label('Amount paid')
                    ->numeric()
                    ->prefix('$')
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(__('Locked once recorded. Payment changes go through an audited correction at the Check-In Desk.')),
                Select::make('payment_method')
                    ->options(PaymentMethod::options())
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('notes')
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('checked_in_at')->whereNull('comp_reason_id'))
            ->description(fn (): string => __('Prepaid cash held for this event: :amount (desk and Prepay List, arrived or not).', [
                'amount' => MembershipSetting::formatMoney(Cents::toFloat(app(PrepayCashService::class)->heldCashForEventCents($this->getOwnerRecord()))),
            ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('member.username')
                    ->label('Member')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('entry_fee')->money()->sortable(),
                TextColumn::make('amount_paid')->money()->sortable(),
                TextColumn::make('payment_method')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add to prepay list')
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
                                modifyRuleUsing: fn ($rule) => $rule->where('event_id', $this->getOwnerRecord()->id),
                            )
                            ->rule(function () {
                                return function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (! app(CapacityService::class)->hasRoom($this->getOwnerRecord()->event_date)) {
                                        $fail(__('The building is at capacity.'));
                                    }
                                };
                            })
                            // A Block (banned without an exception for this
                            // event, deceased, under age) would only be turned
                            // away at the door, after paying and holding a
                            // capacity slot.
                            ->rule(function () {
                                return function (string $attribute, mixed $value, \Closure $fail): void {
                                    $decision = app(AdmissionPolicy::class)->decide(Member::findOrFail($value), $this->getOwnerRecord());

                                    if ($decision->blocksCheckIn()) {
                                        $fail($decision->message);
                                    }
                                };
                            })
                            ->required(),
                        static::priceBandField(fn () => $this->getOwnerRecord(), fn (Get $get) => Member::find($get('member_id'))),
                        TextInput::make('amount_override')
                            ->label('Amount actually paid (optional override)')
                            ->numeric()
                            ->helperText(__('Leave blank to use the computed price. Set this for a partial deposit or an early-bird rate.')),
                        // A real method, not free text: a cash one is held
                        // for this event in its prepay envelope (see
                        // PrepayCashService), which only a known code can say.
                        Select::make('payment_method')
                            ->options(PaymentMethod::options())
                            ->helperText(__('Cash taken here never goes through a register box. Put it straight in this event\'s prepay envelope.')),
                        Textarea::make('notes')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ])
                    ->mutateFormDataUsing(function (array $data): array {
                        $member = Member::findOrFail($data['member_id']);
                        $band = static::resolvePriceBand($this->getOwnerRecord(), $member, $data['price_band_id'] ?? null);
                        $breakdown = app(PricingService::class)->price($member, $this->getOwnerRecord(), $band);
                        $attrs = $breakdown->toAttendanceAttributes();

                        if (filled($data['amount_override'] ?? null)) {
                            $attrs['amount_paid'] = $data['amount_override'];
                        }

                        return [
                            ...$data,
                            'checked_in_by' => auth()->id(),
                            'checked_in_at' => null,
                            'prepaid_ahead' => true,
                            ...$attrs,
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
                $this->bulkUploadAction(),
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

    protected function bulkUploadAction(): Action
    {
        return Action::make('bulkUploadPrepay')
            ->label('Bulk upload prepay list')
            ->visible(fn (): bool => ! $this->isOwnerEventArchived())
            ->schema([
                FileUpload::make('file')
                    ->label('Prepay list file')
                    ->disk('local')
                    ->directory('prepay-uploads')
                    ->acceptedFileTypes([
                        'text/csv',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ])
                    ->required(),
            ])
            ->action(function (array $data): void {
                abort_if($this->isOwnerEventArchived(), 403);

                $path = Storage::disk('local')->path($data['file']);
                $result = app(PrepayListImporter::class)->import($this->getOwnerRecord(), $path, auth()->user());

                Notification::make()
                    ->title(__('Added :count to the prepay list', ['count' => $result['created']]))
                    ->body($result['log'] ? implode("\n", $result['log']) : null)
                    ->success()
                    ->send();

                $this->pruneUploads('prepay-uploads');
            });
    }
}
