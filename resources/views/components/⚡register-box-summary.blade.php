<?php

use App\Models\Event;
use App\Models\MembershipSetting;
use App\Models\Register;
use App\Models\RegisterShift;
use App\Services\PrepayCashService;
use App\Services\RegisterShiftService;
use App\Support\Cents;
use Livewire\Attributes\Computed;
use Livewire\Component;

// Isolated from CheckIn's own Livewire component on purpose: this polls on its
// own clock to reflect drops/closes made from other terminals on the same
// shared cashbox. Polling used to live on the parent page, and Livewire
// cancels a same-component request that's in flight when an unrelated action
// (Open Box, Close Box, ...) is clicked, silently dropping the click. A
// separate component has its own message-bus scope, so its poll can never
// collide with a click on the parent page again.
new class extends Component
{
    public int $registerId;

    #[Computed]
    public function shift(): ?RegisterShift
    {
        $register = Register::find($this->registerId);

        return $register ? app(RegisterShiftService::class)->currentOpenShift($register) : null;
    }

    // Expected close plus the instructor payouts and prepaid cash it takes
    // off, summed once per poll -- expected(), paidOutCents() and
    // prepaidAheadCents() all read from here.
    #[Computed]
    public function closingSummary(): ?array
    {
        return $this->shift ? app(RegisterShiftService::class)->closingSummaryCents($this->shift) : null;
    }

    #[Computed]
    public function expected(): ?float
    {
        return $this->closingSummary ? Cents::toFloat($this->closingSummary['expected']) : null;
    }

    // All payment methods, not just cash -- a "what came in tonight" picture
    // for the desk, distinct from expected()'s box-reconciliation figure.
    #[Computed]
    public function breakdown(): ?array
    {
        return $this->shift ? app(RegisterShiftService::class)->revenueBreakdown($this->shift) : null;
    }

    // breakdown() as one line. Rental and Auction only once there is some,
    // so a club without them sees the line it always had.
    #[Computed]
    public function breakdownLine(): string
    {
        $amounts = collect($this->breakdown ?? [])->map(fn (float $amount): string => MembershipSetting::formatMoney($amount))->all();

        $line = ($this->breakdown['rental'] ?? 0) != 0
            ? __('Event :event · Prepaid :prepay · Subscription :subscription · Rental :rental', $amounts)
            : __('Event :event · Prepaid :prepay · Subscription :subscription', $amounts);

        if (($this->breakdown['auction'] ?? 0) != 0) {
            $line .= ' · '.__('Auction :auction', $amounts);
        }

        return $line.' · '.__('Other :other', $amounts);
    }

    // The non-cash part of breakdown(), per method -- counted in those
    // figures but never in the box.
    #[Computed]
    public function electronic(): array
    {
        return $this->shift ? app(RegisterShiftService::class)->electronicByMethodCents($this->shift) : [];
    }

    // Cash handed to instructors out of this box -- already taken off
    // expected(), shown so the lower figure explains itself.
    #[Computed]
    public function paidOutCents(): int
    {
        return $this->closingSummary['payouts'] ?? 0;
    }

    // Cash handed out for electronic payments -- also off expected(), shown
    // with what came in for it, which isn't in breakdown().
    #[Computed]
    public function exchangedCents(): int
    {
        return $this->closingSummary['exchanged'] ?? 0;
    }

    #[Computed]
    public function exchangeReceived(): array
    {
        return $this->shift && $this->exchangedCents !== 0 ? app(RegisterShiftService::class)->cashExchangesByMethodCents($this->shift) : [];
    }

    // Prepaid cash for later events taken on this shift -- also off
    // expected(), since it goes in each event's own envelope.
    #[Computed]
    public function prepaidAheadCents(): int
    {
        return $this->closingSummary['prepaidAhead'] ?? 0;
    }

    // Tonight's side of the same thing: what was prepaid in cash for the
    // event(s) running now, held outside every box until tonight.
    #[Computed]
    public function heldForTonightCents(): int
    {
        return app(PrepayCashService::class)->heldCashCents(Event::currentQuery()->pluck('id')->all());
    }
};
?>

{{-- role="status" on each line so a poll-driven change (a drop or close from another
terminal sharing this cashbox) is announced to screen readers without staff needing to
re-find these lines after every refresh. --}}
<div wire:poll.10s>
    @if ($this->shift)
        <p role="status" class="text-sm text-gray-500">
            {{ __('Open since :time by :name — opened :opening, expected now :expected', [
                'time' => $this->shift->created_at->isoFormat('LT'),
                'name' => $this->shift->openedBy->name,
                'opening' => \App\Models\MembershipSetting::formatMoney($this->shift->opening_count),
                'expected' => \App\Models\MembershipSetting::formatMoney($this->expected),
            ]) }}
        </p>
        <p role="status" class="text-sm text-gray-500">
            {{ $this->breakdownLine }}
        </p>
        @if ($this->electronic !== [])
            <p role="status" class="text-sm text-gray-500">
                {{ __('Electronic, included above but not in the box: :methods', [
                    'methods' => collect($this->electronic)
                        ->map(fn (int $cents, string $label) => $label.' '.\App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($cents)))
                        ->implode(' · '),
                ]) }}
            </p>
        @endif
        @if ($this->prepaidAheadCents !== 0)
            <p role="status" class="text-sm text-gray-500">
                {{ __('Prepaid cash for later events :amount — in each event\'s prepay envelope, not this box', ['amount' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($this->prepaidAheadCents))]) }}
            </p>
        @endif
        @if ($this->exchangedCents !== 0)
            <p role="status" class="text-sm text-gray-500">
                {{ __('Cash given for electronic payments :amount (received :methods, not included above)', [
                    'amount' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($this->exchangedCents)),
                    'methods' => collect($this->exchangeReceived)
                        ->map(fn (int $cents, string $label) => $label.' '.\App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($cents)))
                        ->implode(' · '),
                ]) }}
            </p>
        @endif
        @if ($this->paidOutCents !== 0)
            <p role="status" class="text-sm text-gray-500">
                {{ __('Paid out to instructors :amount', ['amount' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($this->paidOutCents))]) }}
            </p>
        @endif
    @endif
    @if ($this->heldForTonightCents !== 0)
        <p role="status" class="text-sm text-gray-500">
            {{ __('Prepaid cash held for tonight :amount — in the prepay envelope, not this box', ['amount' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($this->heldForTonightCents))]) }}
        </p>
    @endif
</div>
