<x-filament-panels::page>
    <x-screen-instructions :title="__('How to use Suggestions')">
        <p>{{ __('Ideas staff have sent with "Suggest an improvement" in the user menu (top right), most votes first. Nobody here sees who sent which one.') }}</p>
        <p>{!! __('Press <strong>+1</strong> on the ones you\'d like too; press it again to take your vote back. You can\'t vote on your own. A manager sets each one\'s status and may leave a note under it, which everyone here can read.') !!}</p>
        <p>{{ __('The list shows open suggestions by default. Use the Status filter to see the ones that are Done or Not doing.') }}</p>
    </x-screen-instructions>

    {{ $this->getTable() }}
</x-filament-panels::page>
