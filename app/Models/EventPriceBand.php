<?php

namespace App\Models;

use App\Support\Cents;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One named entry price on an event (e.g. "Sliding scale — $20"). An event
 * with any price tiers is priced only from them: the patron picks one, the
 * desk must choose it, and events.entry_fee is never offered. Each visit
 * keeps the tier it was sold at (attendance.price_band_id/price_band_name).
 * See docs/BLUEPRINT.md "Price tiers".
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
     * "Name — $20.00", for pickers.
     */
    public function label(): string
    {
        return $this->name.' — '.MembershipSetting::formatMoney(Cents::toFloat(Cents::of($this->price)));
    }
}
