<x-filament-panels::page>
    <x-screen-instructions :title="__('How to use the Auction page')">
        <p>{{ __('A bidder number is the member\'s member number, the one on their bidder sign. Record each lot\'s winner and winning bid as it sells at the live auction, or from its bid sheet when the silent auction closes. Typing the number shows whose it is, so a mistake is caught before you save.') }}</p>
        <p>{{ __('When a winner comes to pay, use Check out a bidder: it adds up every lot they won and takes one payment through your register, cash only while your box is open. Then hand over what they won. "Won but not paid" lists who still owes.') }}</p>
        <p>{{ __('A winner can be changed until the lot is paid. After that, a Manager can reverse the checkout, which gives the money back and puts the lots back to unpaid. Training mode on the Check-In Desk applies here too.') }}</p>
    </x-screen-instructions>

    @php($events = $this->getEvents())
    @php($register = $this->getRegister())

    <x-filament::section>
        @if ($this->isTrainingMode())
            <p class="mb-4 text-sm font-medium text-warning-600 dark:text-warning-400">{{ __('Training mode is on — nothing will be saved.') }}</p>
        @endif

        <div class="flex flex-wrap items-end gap-6">
            @if ($events->count() > 1)
                <label class="block text-sm">
                    <span class="mb-1 block font-medium">{{ __('Event') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="eventId">
                            @foreach ($events as $event)
                                <option value="{{ $event->id }}">{{ $event->name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            @elseif ($event = $this->getEvent())
                <p class="text-sm"><span class="font-medium">{{ __('Event') }}:</span> {{ $event->name }}</p>
            @endif

            <p class="text-sm">
                <span class="font-medium">{{ __('Register') }}:</span>
                @if ($register)
                    {{ $this->getOpenShift() ? __(':name, box open', ['name' => $register->name]) : __(':name, no box open (electronic payments only)', ['name' => $register->name]) }}
                @else
                    {{ __('none picked on the Check-In Desk (electronic payments only)') }}
                @endif
            </p>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
