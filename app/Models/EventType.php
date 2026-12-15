<?php

namespace App\Models;

use App\Services\TrainingExampleEvents;
use Database\Factories\EventTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'description', 'sort_order', 'active'])]
class EventType extends Model
{
    /** @use HasFactory<EventTypeFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * A training-mode example event (TrainingExampleEvents) is hidden from
     * every query, so it must not block deleting the event type it copies.
     */
    protected static function booted(): void
    {
        static::deleting(function (EventType $type): void {
            TrainingExampleEvents::examples()->where('event_type_id', $type->id)->get()->each->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function instructorPayRates(): HasMany
    {
        return $this->hasMany(InstructorPayRate::class);
    }
}
