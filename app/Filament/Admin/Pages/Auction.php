<?php

namespace App\Filament\Admin\Pages;

use App\Exceptions\AuctionRefused;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Models\AuctionLot;
use App\Models\Event;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Models\Register;
use App\Models\RegisterShift;
use App\Services\AuctionService;
use App\Services\RegisterShiftService;
use App\Support\Cents;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * The desk's screen for an event's auction on the night (run-auction,
 * Door+): record each lot's winner by bidder number (the member's member
 * number) as it sells or from the bid sheet at close, and check each winner
 * out with one payment for everything they won. Money goes through the
 * register the login uses at the Check-In Desk. The rules and writes are
 * AuctionService's; every action re-checks its gate here. Training mode on
 * the Check-In Desk applies here too.
 */
class Auction extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesPageLabels;

    protected string $view = 'filament.admin.pages.auction';

    protected static ?string $title = 'Auction';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static ?string $navigationLabel = 'Auction';

    protected static string|UnitEnum|null $navigationGroup = 'Front of House';

    protected static ?int $navigationSort = 3;

    public ?int $eventId = null;

    public static function canAccess(): bool
    {
        return Gate::allows('run-auction');
    }

    public function mount(): void
    {
        $this->eventId = $this->getEvents()->first()?->id;
    }

    /**
     * Tonight's events (Event::currentQuery()) that run an auction.
     *
     * @return Collection<int, Event>
     */
    public function getEvents(): Collection
    {
        return Event::currentQuery()->where('has_auction', true)->orderBy('starts_at')->get();
    }

    /**
     * The picked event, re-resolved against tonight's auction events so a
     * forged id reaches nothing.
     */
    public function getEvent(): ?Event
    {
        return $this->eventId ? $this->getEvents()->firstWhere('id', $this->eventId) : null;
    }

    public function updatedEventId(): void
    {
        $this->resetTable();
    }

    public function isTrainingMode(): bool
    {
        return (bool) session('checkin.training_mode', false);
    }

    /**
     * The register this login uses at the Check-In Desk.
     */
    public function getRegister(): ?Register
    {
        $id = auth()->user()->default_register_id;

        return $id ? Register::find($id) : null;
    }

    /**
     * Its open box, if any. None in training mode, like the desk.
     */
    public function getOpenShift(): ?RegisterShift
    {
        $register = $this->getRegister();

        return ! $this->isTrainingMode() && $register ? app(RegisterShiftService::class)->currentOpenShift($register) : null;
    }

    /**
     * The desk's methods, less the cash ones while no box is open.
     *
     * @return array<string, string>
     */
    public function paymentMethodOptions(): array
    {
        $options = PaymentMethod::deskOptions();

        if ($this->getOpenShift() === null) {
            $options = array_diff_key($options, array_flip(PaymentMethod::cashCodes()->all()));
        }

        return $options;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => AuctionLot::query()
                ->where('event_id', $this->getEvent()?->id ?? 0)
                ->with('winner'))
            ->defaultSort('lot_number')
            ->paginated(false)
            ->emptyStateHeading(fn (): string => $this->getEvent() ? __('No lots yet') : __('No auction tonight'))
            ->emptyStateDescription(fn (): string => $this->getEvent()
                ? __('A Manager adds lots on the event\'s page, under Auction lots.')
                : __('An event shows here on its night once an Admin turns on "Auction at this event" on it.'))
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
                    ->formatStateUsing(fn ($state): string => $state->label()),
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
            ->filters([
                Filter::make('unpaid')
                    ->label(__('Won but not paid'))
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('winning_member_id')->whereNull('auction_payment_id')),
            ])
            ->headerActions([
                $this->checkoutAction(),
                Action::make('bidderSigns')
                    ->label(__('Print bidder signs'))
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->visible(fn (): bool => $this->getEvent() !== null)
                    ->url(fn (): ?string => $this->getEvent() ? route('auction-bidder-signs', $this->getEvent()) : null, shouldOpenInNewTab: true),
                Action::make('bidSheets')
                    ->label(__('Print bid sheets'))
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->visible(fn (): bool => $this->getEvent() !== null)
                    ->url(fn (): ?string => $this->getEvent() ? route('auction-bid-sheets', $this->getEvent()) : null, shouldOpenInNewTab: true),
            ])
            ->recordActions([
                $this->recordWinnerAction(),
                $this->clearWinnerAction(),
                $this->reverseCheckoutAction(),
            ]);
    }

    public function recordWinnerAction(): Action
    {
        return Action::make('recordWinner')
            ->label(fn (AuctionLot $record): string => $record->winning_member_id ? __('Change winner') : __('Record winner'))
            ->icon(Heroicon::OutlinedTrophy)
            ->modalHeading(fn (AuctionLot $record): string => __('Lot :number: :title', ['number' => $record->lot_number, 'title' => $record->title]))
            ->fillForm(fn (AuctionLot $record): array => [
                'bidder_number' => $record->winner?->member_number,
                'winning_bid' => $record->winning_bid,
            ])
            ->schema([
                $this->bidderNumberField(),
                $this->bidderLookup(),
                TextInput::make('winning_bid')
                    ->label(__('Winning bid'))
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->required(),
            ])
            ->visible(fn (AuctionLot $record): bool => ! $record->isPaid())
            ->action(function (AuctionLot $record, array $data): void {
                abort_unless(Gate::allows('run-auction'), 403);
                abort_unless($record->event_id === $this->getEvent()?->id, 404);

                if ($this->haltForTraining()) {
                    return;
                }

                try {
                    $lot = app(AuctionService::class)->recordWinner($record, (int) $data['bidder_number'], (string) $data['winning_bid'], auth()->user());
                } catch (AuctionRefused $refused) {
                    Notification::make()->title($refused->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title(__('Lot :number: :name, :amount', [
                        'number' => $lot->lot_number,
                        'name' => $lot->winner->displayName(),
                        'amount' => MembershipSetting::formatMoney((float) $lot->winning_bid),
                    ]))
                    ->success()
                    ->send();
            });
    }

    public function clearWinnerAction(): Action
    {
        return Action::make('clearWinner')
            ->label(__('Clear winner'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('The lot goes back to having no winner.'))
            ->visible(fn (AuctionLot $record): bool => $record->winning_member_id !== null && ! $record->isPaid())
            ->action(function (AuctionLot $record): void {
                abort_unless(Gate::allows('run-auction'), 403);
                abort_unless($record->event_id === $this->getEvent()?->id, 404);

                if ($this->haltForTraining()) {
                    return;
                }

                try {
                    app(AuctionService::class)->clearWinner($record, auth()->user());
                } catch (AuctionRefused $refused) {
                    Notification::make()->title($refused->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('Winner cleared'))->success()->send();
            });
    }

    public function checkoutAction(): Action
    {
        return Action::make('checkout')
            ->label(__('Check out a bidder'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(fn (): bool => $this->getEvent() !== null)
            ->schema([
                $this->bidderNumberField(),
                Placeholder::make('owed')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => $this->owedSummary($get('bidder_number'), $get('payment_method'))),
                Select::make('payment_method')
                    ->label(__('Payment method'))
                    ->options(fn (): array => $this->paymentMethodOptions())
                    ->live()
                    ->required()
                    ->helperText(fn (Get $get): ?string => $this->getOpenShift() === null
                        ? __('No box is open on your register, so cash isn\'t offered.')
                        : PaymentMethod::feeHelperText($get('payment_method'))),
            ])
            ->modalSubmitActionLabel(__('Take payment'))
            ->action(function (array $data): void {
                abort_unless(Gate::allows('run-auction'), 403);
                $event = $this->getEvent();
                abort_unless($event !== null, 404);
                abort_unless(array_key_exists($data['payment_method'], $this->paymentMethodOptions()), 422);

                if ($this->haltForTraining()) {
                    return;
                }

                $member = app(AuctionService::class)->memberForBidderNumber((int) $data['bidder_number']);

                if (! $member) {
                    Notification::make()->title(__('No member has bidder number :number.', ['number' => (int) $data['bidder_number']]))->danger()->send();

                    return;
                }

                try {
                    $payment = app(AuctionService::class)->checkout($member, $event, $data['payment_method'], $this->getOpenShift(), auth()->user());
                } catch (AuctionRefused $refused) {
                    Notification::make()->title($refused->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title(__(':name paid :amount', ['name' => $member->displayName(), 'amount' => MembershipSetting::formatMoney((float) $payment->amount)]))
                    ->body(__('Lots :lots. Hand over what they won.', ['lots' => $payment->lots()->orderBy('lot_number')->pluck('lot_number')->implode(', ')]))
                    ->success()
                    ->send();
            });
    }

    public function reverseCheckoutAction(): Action
    {
        return Action::make('reverseCheckout')
            ->label(__('Reverse checkout'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (AuctionLot $record): bool => $record->isPaid() && Gate::allows('reverse-auction-checkout'))
            ->modalDescription(fn (AuctionLot $record): string => __('Gives back the whole checkout this lot was paid in: :amount for lots :lots. Those lots go back to unpaid.', [
                'amount' => MembershipSetting::formatMoney((float) $record->payment->amount),
                'lots' => $record->payment->lots()->orderBy('lot_number')->pluck('lot_number')->implode(', '),
            ]))
            ->schema([
                Select::make('payment_method')
                    ->label(__('Give the money back by'))
                    ->options(fn (): array => $this->paymentMethodOptions())
                    ->required(),
                Textarea::make('reason')
                    ->label(__('Reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (AuctionLot $record, array $data): void {
                abort_unless(Gate::allows('reverse-auction-checkout'), 403);
                abort_unless($record->event_id === $this->getEvent()?->id && $record->payment !== null, 404);
                abort_unless(array_key_exists($data['payment_method'], $this->paymentMethodOptions()), 422);

                if ($this->haltForTraining()) {
                    return;
                }

                try {
                    $reversal = app(AuctionService::class)->reverseCheckout($record->payment, $data['payment_method'], $this->getOpenShift(), $data['reason'], auth()->user());
                } catch (AuctionRefused $refused) {
                    Notification::make()->title($refused->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title(__('Checkout reversed: give back :amount', ['amount' => MembershipSetting::formatMoney(abs((float) $reversal->amount))]))
                    ->success()
                    ->send();
            });
    }

    private function bidderNumberField(): TextInput
    {
        return TextInput::make('bidder_number')
            ->label(__('Bidder number'))
            ->helperText(__('The number on their bidder sign: their member number.'))
            ->integer()
            ->minValue(1)
            ->required()
            ->live(debounce: 400);
    }

    /**
     * Who a typed bidder number belongs to, announced as it changes, so a
     * mistyped number is caught before anything is saved.
     */
    private function bidderLookup(): Placeholder
    {
        return Placeholder::make('bidder')
            ->hiddenLabel()
            ->content(function (Get $get): HtmlString {
                $member = $this->bidderFor($get('bidder_number'));

                return $this->status(match (true) {
                    blank($get('bidder_number')) => '',
                    $member === null => __('No member has that bidder number.'),
                    default => __('Bidder: :name', ['name' => $member->displayName()]),
                });
            });
    }

    /**
     * The lots the typed bidder owes for, and the total with the picked
     * method's fee.
     */
    private function owedSummary(mixed $bidderNumber, ?string $paymentMethod): HtmlString
    {
        $event = $this->getEvent();
        $member = $this->bidderFor($bidderNumber);

        if (blank($bidderNumber) || $event === null) {
            return $this->status('');
        }
        if ($member === null) {
            return $this->status(__('No member has that bidder number.'));
        }

        $lots = app(AuctionService::class)->outstandingLots($member, $event);

        if ($lots->isEmpty()) {
            return $this->status(__(':name has nothing to pay for this auction.', ['name' => $member->displayName()]));
        }

        $bidsCents = $lots->sum(fn (AuctionLot $lot): int => Cents::of($lot->winning_bid));
        $feeCents = Cents::of(PaymentMethod::feeFor($paymentMethod));

        return $this->status(__(':name owes :total for lots :lots.', [
            'name' => $member->displayName(),
            'total' => MembershipSetting::formatMoney(Cents::toFloat($bidsCents + $feeCents)),
            'lots' => $lots->pluck('lot_number')->implode(', '),
        ]));
    }

    private function bidderFor(mixed $bidderNumber): ?Member
    {
        return filled($bidderNumber) && ctype_digit((string) $bidderNumber)
            ? app(AuctionService::class)->memberForBidderNumber((int) $bidderNumber)
            : null;
    }

    private function status(string $text): HtmlString
    {
        return new HtmlString('<p role="status" class="text-sm font-medium">'.e($text).'</p>');
    }

    private function haltForTraining(): bool
    {
        if (! $this->isTrainingMode()) {
            return false;
        }

        Notification::make()
            ->title(__('Practice only — nothing saved'))
            ->body(__('Training mode is on at the Check-In Desk.'))
            ->warning()
            ->send();

        return true;
    }
}
