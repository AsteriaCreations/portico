<?php

namespace App\Filament\Concerns;

use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\Member;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;

/**
 * The "Price tier" field on a form that writes a visit (the event's
 * Attendance and Prepay List tabs, a member's Attendance tab), and its
 * server-side check. Shown and required only for an event with tiers;
 * there's no default, so whoever records the visit has to pick the price
 * actually paid. Once the member is chosen, it offers only the tiers they
 * may be sold (Event::priceBandsFor()) and names what unlocks the rest.
 * See EventPriceBand.
 */
trait PicksPriceBand
{
    /**
     * @param  Closure(Get): ?Event  $event  the event the visit is for, given the form's state
     * @param  Closure(Get): ?Member  $member  the member the visit is for, given the form's state
     */
    protected static function priceBandField(Closure $event, Closure $member): Select
    {
        $offered = function (Get $get) use ($event, $member): Collection {
            $forEvent = $event($get);
            $forMember = $member($get);

            if ($forEvent === null) {
                return collect();
            }

            return $forMember === null ? $forEvent->priceBands : $forEvent->priceBandsFor($forMember);
        };

        return Select::make('price_band_id')
            ->label(__('Price tier'))
            ->placeholder(__('Pick the price they paid'))
            ->options(fn (Get $get): array => $offered($get)
                ->mapWithKeys(fn (EventPriceBand $band): array => [$band->id => $band->label()])
                ->all())
            ->helperText(function (Get $get) use ($event, $offered): ?string {
                $withheld = $event($get)?->priceBands
                    ->loadMissing('qualifyingEvents')
                    ->reject(fn (EventPriceBand $band): bool => $band->qualifyingEvents->isEmpty())
                    ->diff($offered($get));

                return $withheld?->isNotEmpty()
                    ? $withheld->map(fn (EventPriceBand $band): string => $band->requirementLabel())->join(' · ')
                    : null;
            })
            ->required(fn (Get $get): bool => $event($get)?->hasPriceBands() ?? false)
            ->visible(fn (Get $get): bool => $event($get)?->hasPriceBands() ?? false);
    }

    /**
     * The submitted tier, re-checked against the event's own and the
     * member's eligibility: null for an event without tiers; a missing,
     * forged or locked tier on a tiered one is refused.
     */
    protected static function resolvePriceBand(Event $event, Member $member, mixed $id): ?EventPriceBand
    {
        if (! $event->hasPriceBands()) {
            return null;
        }

        $band = filled($id) ? $event->priceBands()->whereKey($id)->first() : null;
        abort_if($band === null, 422, __('Pick a price tier.'));
        abort_unless($band->isAvailableTo($member), 422, __('This member hasn\'t been to an event that unlocks that price tier.'));

        return $band;
    }
}
