<?php

namespace App\Models;

use App\Support\Cents;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One named entry price on an event (e.g. "Sliding scale — $20"). An event
 * with any price tiers is priced only from them: the patron picks one, the
 * desk must choose it, and events.entry_fee is never offered. Each visit
 * keeps the tier it was sold at (attendance.price_band_id/price_band_name).
 * A tier with qualifying events is offered only to members who arrived at
 * one of them (isAvailableTo()). See docs/BLUEPRINT.md "Price tiers".
 */
#[Fillable(['event_id', 'name', 'price', 'sort_order'])]
class EventPriceBand extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * The events that unlock this tier (e.g. training nights). None: the
     * tier is open to everyone.
     *
     * @return BelongsToMany<Event, $this>
     */
    public function qualifyingEvents(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_price_band_qualifiers')->withTimestamps();
    }

    /**
     * Whether the member may be sold this tier: it has no qualifying events,
     * or they arrived (checked_in_at set) at any one of them. A prepay they
     * never arrived for doesn't count. For all of an event's tiers at once,
     * Event::priceBandsFor() asks the database once.
     */
    public function isAvailableTo(Member $member): bool
    {
        $required = $this->qualifyingEvents->modelKeys();

        return $this->isUnlockedBy($required === [] ? [] : static::arrivedEventIds($member, $required));
    }

    /**
     * The rule itself: open, or one of its qualifying events is among those
     * the member arrived at.
     *
     * @param  list<int>  $arrivedEventIds  from arrivedEventIds()
     */
    public function isUnlockedBy(array $arrivedEventIds): bool
    {
        $required = $this->qualifyingEvents->modelKeys();

        return $required === [] || array_intersect($required, $arrivedEventIds) !== [];
    }

    /**
     * Of the given events, the ones the member arrived at.
     *
     * @param  list<int>  $eventIds
     * @return list<int>
     */
    public static function arrivedEventIds(Member $member, array $eventIds): array
    {
        return $member->attendance()
            ->whereIn('event_id', $eventIds)
            ->whereNotNull('checked_in_at')
            ->pluck('event_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * "Name — $20.00", for pickers.
     */
    public function label(): string
    {
        return $this->name.' — '.MembershipSetting::formatMoney(Cents::toFloat(Cents::of($this->price)));
    }

    /**
     * What unlocks this tier, so the desk can say why it isn't offered:
     * "Trained — $20.00 needs a visit to Mar 3, 2027 — Training or Mar 17,
     * 2027 — Training". Null for an open tier.
     */
    public function requirementLabel(): ?string
    {
        if ($this->qualifyingEvents->isEmpty()) {
            return null;
        }

        return __(':tier needs a visit to :events', [
            'tier' => $this->label(),
            'events' => $this->qualifyingEvents
                ->sortBy('event_date')
                ->map(fn (Event $event): string => $event->label())
                ->join(', ', ' '.__('or').' '),
        ]);
    }
}
