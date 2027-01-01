{{-- Printable bidder signs (route auction-bidder-signs), one per member with a
visit at the event. A standalone page outside the panel, so it carries its own
CSS rather than Tailwind utilities. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Bidder signs — :event', ['event' => $event->name]) }}</title>
    <style>
        body { margin: 0; padding: 24px 16px; background: #fff; color: #111; font-family: system-ui, sans-serif; }
        h1 { margin: 0 0 16px; font-size: 18px; }
        .signs { display: grid; grid-template-columns: repeat(auto-fill, minmax(3.5in, 1fr)); gap: 16px; }
        .sign { padding: 16px; border: 1px dashed #999; border-radius: 8px; text-align: center; break-inside: avoid; }
        .org { margin: 0; font-size: 12px; color: #444; }
        .number { margin: 4px 0; font-size: 96px; font-weight: 700; line-height: 1; font-variant-numeric: tabular-nums; }
        .name { margin: 0; font-size: 18px; }
        .none { font-size: 14px; }
        .actions { margin-bottom: 16px; }
        .actions button { font: inherit; padding: 8px 16px; cursor: pointer; }
        @media print { .actions, h1 { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>
    <h1>{{ __('Bidder signs — :event', ['event' => $event->name]) }}</h1>

    @if ($members->isEmpty())
        <p class="none">{{ __('No one is checked in or prepaid for this event yet. Signs for others: write their member number on a blank sign.') }}</p>
    @else
        <div class="signs">
            @foreach ($members as $member)
                <div class="sign">
                    @if (filled($orgName))
                        <p class="org">{{ $orgName }}</p>
                    @endif
                    <p class="number">{{ $member->member_number }}</p>
                    <p class="name">{{ $member->displayName() }}</p>
                </div>
            @endforeach
        </div>
    @endif
</body>
</html>
