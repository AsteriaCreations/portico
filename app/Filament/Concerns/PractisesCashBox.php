<?php

namespace App\Filament\Concerns;

use App\Models\MembershipSetting;
use App\Models\PaymentMethod;
use App\Support\Cents;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

/**
 * The Check-In Desk's practice cash box, for training mode. Training mode
 * ignores the register's real box, so a trainee practises the whole round —
 * open the box, take cash, drop, close and count — without touching it. The
 * practice box lives in the session only (per register): nothing is saved,
 * and leaving training mode or signing out throws it away.
 *
 * Relies on the host page for $trainingMode, getCurrentRegister() and
 * formatCurrency().
 */
trait PractisesCashBox
{
    /**
     * The practice box open on the selected register, or null: none open,
     * or not in training mode. Amounts are in cents.
     *
     * @return array{opened_at: string, opening: int, cash: int, other: int, drops: int}|null
     */
    public function practiceBox(): ?array
    {
        $register = $this->getCurrentRegister();

        if (! $this->trainingMode || ! $register) {
            return null;
        }

        return session('checkin.practice_box.'.$register->id);
    }

    /**
     * What the practice box should hold now: the opening count plus the cash
     * taken, less drops.
     *
     * @param  array{opening: int, cash: int, other: int, drops: int}  $box
     */
    public function practiceBoxExpectedCents(array $box): int
    {
        return $box['opening'] + $box['cash'] + $box['other'] - $box['drops'];
    }

    /**
     * Adds a practice payment to the practice box when it was paid in cash,
     * as the real box would count it. Anything else isn't in the box.
     */
    protected function notePracticeCash(?string $paymentMethod, float $amount, string $bucket = 'cash'): void
    {
        $box = $this->practiceBox();

        if ($box === null || $amount <= 0 || ! PaymentMethod::cashCodes()->contains($paymentMethod)) {
            return;
        }

        $box[$bucket] += Cents::of($amount);
        $this->putPracticeBox($box);
    }

    /**
     * Whether practice Close Box waits for a drop, mirroring the real rule
     * (require_drop_before_close): cash was taken and nothing dropped yet.
     */
    public function practiceCloseNeedsDropFirst(): bool
    {
        $box = $this->practiceBox();

        return $box !== null
            && MembershipSetting::current()->require_drop_before_close
            && $box['drops'] === 0
            && $box['cash'] + $box['other'] > 0;
    }

    public function openPracticeBoxAction(): Action
    {
        return Action::make('openPracticeBox')
            ->label(__('Open Box'))
            ->schema([
                TextInput::make('opening_count')
                    ->label(__('Opening count'))
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->default(MembershipSetting::current()->default_opening_float)
                    ->required(),
            ])
            ->visible(fn (): bool => $this->trainingMode && $this->getCurrentRegister() && $this->practiceBox() === null)
            ->action(function (array $data): void {
                abort_unless($this->trainingMode && $this->getCurrentRegister(), 404);

                $this->putPracticeBox([
                    'opened_at' => now()->toIso8601String(),
                    'opening' => Cents::of($data['opening_count']),
                    'cash' => 0,
                    'other' => 0,
                    'drops' => 0,
                ]);

                Notification::make()
                    ->title(__('Practice box opened'))
                    ->body(__('Cash can now be taken for practice. Nothing is saved, and the real box is untouched.'))
                    ->success()
                    ->send();
            });
    }

    public function recordPracticeDropAction(): Action
    {
        return Action::make('recordPracticeDrop')
            ->label(__('Record a drop'))
            ->schema([
                TextInput::make('amount')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->required(),
                Textarea::make('reason')
                    ->maxLength(255),
            ])
            ->visible(fn (): bool => $this->practiceBox() !== null)
            ->action(function (array $data): void {
                $box = $this->practiceBox();
                abort_unless($box, 404);

                $box['drops'] += Cents::of($data['amount']);
                $this->putPracticeBox($box);

                Notification::make()->title(__('Practice drop recorded'))->success()->send();
            });
    }

    public function recordPracticeOtherPaymentAction(): Action
    {
        return Action::make('recordPracticeOtherPayment')
            ->label(__('Record other payment'))
            ->schema([
                Select::make('payment_method')
                    ->options(PaymentMethod::options())
                    ->required(),
                TextInput::make('amount')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->required(),
                Textarea::make('notation')
                    ->label(__('What was this for?'))
                    ->required()
                    ->maxLength(255),
            ])
            ->visible(fn (): bool => $this->practiceBox() !== null)
            ->action(function (array $data): void {
                abort_unless($this->practiceBox(), 404);

                $this->notePracticeCash($data['payment_method'], (float) $data['amount'], 'other');

                Notification::make()->title(__('Practice payment recorded'))->success()->send();
            });
    }

    public function closePracticeBoxAction(): Action
    {
        return Action::make('closePracticeBox')
            ->label(__('Close Box'))
            ->schema([
                TextInput::make('closing_count')
                    ->label(__('Final count'))
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->required(),
                Textarea::make('notes')
                    ->maxLength(255),
            ])
            ->visible(fn (): bool => $this->practiceBox() !== null && ! $this->practiceCloseNeedsDropFirst())
            ->action(function (array $data): void {
                $box = $this->practiceBox();
                abort_unless($box, 404);
                abort_if($this->practiceCloseNeedsDropFirst(), 403);

                $expected = $this->practiceBoxExpectedCents($box);
                $variance = Cents::of($data['closing_count']) - $expected;
                $label = $variance === 0 ? __('exact') : ($variance > 0 ? __('over') : __('short'));

                session()->forget('checkin.practice_box.'.$this->getCurrentRegister()->id);

                Notification::make()
                    ->title(__('Practice box closed — :amount :label', ['amount' => $this->formatCurrency(Cents::toFloat(abs($variance))), 'label' => $label]))
                    ->body(__('Expected :expected, counted :counted. Nothing was saved.', [
                        'expected' => $this->formatCurrency(Cents::toFloat($expected)),
                        'counted' => $this->formatCurrency((float) $data['closing_count']),
                    ]))
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  array{opened_at: string, opening: int, cash: int, other: int, drops: int}  $box
     */
    private function putPracticeBox(array $box): void
    {
        session(['checkin.practice_box.'.$this->getCurrentRegister()->id => $box]);
    }
}
