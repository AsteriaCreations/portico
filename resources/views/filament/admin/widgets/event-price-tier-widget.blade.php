<x-filament-widgets::widget>
    @php($lineItems = $this->getLineItems())

    @if ($lineItems)
        <x-filament::section :heading="__('Price tiers')">
            <table class="w-full text-sm tabular-nums">
                <thead>
                    <tr>
                        <th scope="col" class="px-3 py-2 text-start">{{ __('Tier') }}</th>
                        <th scope="col" class="px-3 py-2 text-end">{{ __('Price') }}</th>
                        <th scope="col" class="px-3 py-2 text-start">{{ __('Who can pick it') }}</th>
                        <th scope="col" class="px-3 py-2 text-end">{{ __('Prepaid, not yet arrived') }}</th>
                        <th scope="col" class="px-3 py-2 text-end">{{ __('Arrived') }}</th>
                        <th scope="col" class="px-3 py-2 text-end">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lineItems as $lineItem)
                        <tr>
                            <td class="px-3 py-2">{{ $lineItem['name'] }}</td>
                            <td class="px-3 py-2 text-end">{{ $lineItem['price'] }}</td>
                            <td class="px-3 py-2">{{ $lineItem['who'] }}</td>
                            <td class="px-3 py-2 text-end">{{ $lineItem['expected'] }}</td>
                            <td class="px-3 py-2 text-end">{{ $lineItem['arrived'] }}</td>
                            <td class="px-3 py-2 text-end">{{ $lineItem['total'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold">
                        <td colspan="3" class="px-3 py-2">{{ __('Total') }}</td>
                        <td class="px-3 py-2 text-end">{{ $lineItems->sum('expected') }}</td>
                        <td class="px-3 py-2 text-end">{{ $lineItems->sum('arrived') }}</td>
                        <td class="px-3 py-2 text-end">{{ $lineItems->sum('total') }}</td>
                    </tr>
                </tfoot>
            </table>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
