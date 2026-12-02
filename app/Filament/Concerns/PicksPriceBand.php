<?php

namespace App\Filament\Concerns;

use App\Models\Event;
use App\Models\EventPriceBand;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The "Price tier" field on a form that writes a visit (the event's
 * Attendance and Prepay List tabs, a member's Attendance tab), and its
 * server-side check. Shown and required only for an event with tiers;
 * there's no default, so whoever records the visit has to pick the price
 * actually paid. See EventPriceBand.
 */
trait PicksPriceBand
{
    /**
     * @param  Closure(Get): ?Event  $event  the event the visit is for, given the form's state
     */
    protected static function priceBandField(Closure $event): Select
    {
        return Select::make('price_band_id')
            ->label(__('Price tier'))
            ->placeholder(__('Pick the price they paid'))
            ->options(fn (Get $get): array => $event($get)?->priceBands
                ->mapWithKeys(fn (EventPriceBand $band): array => [$band->id => $band->label()])
                ->all() ?? [])
            ->required(fn (Get $get): bool => $event($get)?->hasPriceBands() ?? false)
            ->visible(fn (Get $get): bool => $event($get)?->hasPriceBands() ?? false);
    }

    /**
     * The submitted tier, re-checked against the event's own: null for an
     * event without tiers; a missing or forged id on a tiered one is refused.
     */
    protected static function resolvePriceBand(Event $event, mixed $id): ?EventPriceBand
    {
        if (! $event->hasPriceBands()) {
            return null;
        }

        $band = filled($id) ? $event->priceBands()->whereKey($id)->first() : null;
        abort_if($band === null, 422, __('Pick a price tier.'));

        return $band;
    }
}
