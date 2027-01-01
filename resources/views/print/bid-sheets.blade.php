{{-- Printable silent auction bid sheets (route auction-bid-sheets): one page
per silent lot with its number, title and donor filled in, then a blank sheet
for a lot added on the night. Bidders write their bidder number (member number)
and bid on the next empty line. A standalone page outside the panel, so it
carries its own CSS rather than Tailwind utilities. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Bid sheets — :event', ['event' => $event->name]) }}</title>
    <style>
        @page { margin: 0.6in; }
        body { margin: 0; padding: 24px 16px; background: #fff; color: #111; font-family: system-ui, sans-serif; }
        .actions { margin-bottom: 16px; }
        .actions button { font: inherit; padding: 8px 16px; cursor: pointer; }
        .sheet { max-width: 7.3in; margin: 0 auto 32px; break-after: page; }
        .sheet:last-child { break-after: auto; }
        .title { margin: 0 0 12px; font-size: 22px; text-align: center; }
        .org { margin: 0; font-size: 12px; color: #444; text-align: center; }
        .head { display: flex; gap: 16px; align-items: stretch; margin-bottom: 14px; }
        .lot { flex: 0 0 1.5in; border: 2px solid #111; text-align: center; padding: 6px; }
        .lot .label { margin: 0; font-size: 14px; font-weight: 700; }
        .lot .number { margin: 0; font-size: 64px; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
        .item { flex: 1; display: flex; flex-direction: column; gap: 10px; }
        .field { border-bottom: 1.5px solid #111; padding-bottom: 4px; min-height: 0.45in; }
        .field .label { display: block; font-size: 12px; font-weight: 700; color: #444; }
        .field .value { font-size: 20px; font-weight: 600; }
        .field .value.small { font-size: 15px; font-weight: 400; }
        .terms { display: flex; gap: 16px; margin-bottom: 12px; }
        .terms .field { flex: 1; }
        .howto { margin: 0 0 10px; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1.5px solid #111; padding: 0 8px; }
        th { background: #e6e6e6; text-align: left; font-size: 14px; height: 0.3in; }
        td { height: 0.3in; }
        td.n, th.n { width: 0.45in; text-align: center; color: #777; font-size: 12px; }
        tbody td { border-top-color: #999; border-bottom-color: #999; }
        @media print { .actions { display: none; } body { padding: 0; } .sheet { margin: 0 auto; } }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    @foreach ([...$lots, null] as $lot)
        <section class="sheet">
            @if (filled($orgName))
                <p class="org">{{ $orgName }}</p>
            @endif
            <h1 class="title">{{ __('Silent Auction Bid Sheet') }}</h1>

            <div class="head">
                <div class="lot">
                    <p class="label">{{ __('LOT') }}</p>
                    <p class="number">{{ $lot?->lot_number }}</p>
                </div>
                <div class="item">
                    <div class="field">
                        <span class="label">{{ __('Item') }}</span>
                        <span class="value">{{ $lot?->title }}</span>
                    </div>
                    <div class="field">
                        <span class="label">{{ __('Donated by') }}</span>
                        <span class="value small">{{ $lot?->donor }}</span>
                    </div>
                </div>
            </div>

            <div class="terms">
                <div class="field"><span class="label">{{ __('Opening bid') }}</span></div>
                <div class="field"><span class="label">{{ __('Minimum raise') }}</span></div>
                <div class="field"><span class="label">{{ __('Bidding closes at') }}</span></div>
            </div>

            <p class="howto"><strong>{{ __('To bid:') }}</strong> {{ __('write your bidder number (your member number, on your bidder sign) and your bid on the next empty line. Each bid must beat the one above it by at least the minimum raise. The last line when bidding closes wins.') }}</p>

            <table>
                <thead>
                    <tr>
                        <th scope="col" class="n">#</th>
                        <th scope="col" style="width: 48%">{{ __('Bidder number') }}</th>
                        <th scope="col">{{ __('Bid') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @for ($line = 1; $line <= 20; $line++)
                        <tr><td class="n">{{ $line }}</td><td></td><td></td></tr>
                    @endfor
                </tbody>
            </table>
        </section>
    @endforeach
</body>
</html>
