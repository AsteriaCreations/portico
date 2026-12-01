<x-filament-panels::page>
    <x-screen-instructions :title="__('How to use Desk Undo')">
        <p>{{ __('Takes back a mistake on the Check-In Desk: a refund given by mistake (they\'re checked back in, paid, and you collect the money again) a departure recorded by mistake (they\'re back in the building), a subscription or day pass sold by mistake (you hand the money back), or a whole check-in (the visit is voided, you hand back what they paid, and they can check in fresh). A sale a visit used goes together with that check-in.') }}</p>
        <p>{{ __('Door staff see the last member they served, and can undo within the desk refund window while the register shift is open. Managers and above can pick any member checked in tonight.') }}</p>
        <p>{{ __('Tick what to undo and give a reason. Every undo stays on the member\'s record, and the Owners are notified. Training mode on the Check-In Desk applies here too.') }}</p>
    </x-screen-instructions>

    @php($member = $this->getMember())

    <x-filament::section>
        @if ($this->isTrainingMode())
            <p class="mb-4 text-sm font-medium text-warning-600 dark:text-warning-400">{{ __('Training mode is on — nothing will be saved.') }}</p>
        @endif

        @unless ($this->canPickAnyMember())
            <p class="mb-4 text-sm">
                @if ($member)
                    {{ __('Your last member: :name', ['name' => $member->displayName()]) }}
                @else
                    {{ __('Nothing to undo yet: you haven\'t served anyone recently.') }}
                @endif
            </p>
        @endunless

        {{ $this->form }}

        {{-- Announced when the picked member changes. --}}
        <p role="status" class="mt-4 text-sm text-gray-500">
            @if ($member && $this->getActivities()->isEmpty())
                {{ __('Nothing to undo for :name tonight.', ['name' => $member->displayName()]) }}
            @endif
        </p>

        @if ($this->undoAction->isVisible())
            <div class="mt-4">
                {{ $this->undoAction }}
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
