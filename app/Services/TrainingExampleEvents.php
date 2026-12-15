<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\Scopes\TrainingExampleScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The example events the Check-In Desk's training mode practises on, and
 * (through TrainingExampleMembers) the made-up members checked in to them: one
 * "Practice: ..." copy of the latest real event of each event type, with its
 * fees, price tiers and add-ons, open for check-in right now. Refreshed each
 * time the desk enters or reloads training mode, so prices follow the real
 * events and an example never goes stale overnight. Each copy is updated in
 * place, so another trainee's desk keeps its pick.
 *
 * Example events are hidden everywhere else (TrainingExampleScope), and
 * training mode saves nothing, so no visit, prepay or comp ever points at
 * one.
 */
class TrainingExampleEvents
{
    /**
     * How long before now an example starts, and after now it ends.
     */
    private const STARTED_MINUTES_AGO = 60;

    private const ENDS_IN_HOURS = 6;

    /**
     * Brings the examples in line with the latest real event of each type
     * and returns them.
     *
     * @return Collection<int, Event>
     */
    public function refresh(User $by): Collection
    {
        $examples = DB::transaction(function () use ($by): Collection {
            // The practice visits point at these events; the members'
            // refresh below makes them again.
            Attendance::withoutGlobalScope(TrainingExampleScope::class)->where('is_training_example', true)->delete();

            $examples = static::examples()->orderBy('id')->get();
            $kept = [];

            foreach ($this->sources() as $source) {
                $example = $examples->first(fn (Event $event): bool => $event->event_type_id === $source->event_type_id && ! in_array($event->id, $kept, true))
                    ?? new Event;

                $this->copy($source, $example, $by);
                $kept[] = $example->id;
            }

            // Examples whose event type has no real event any more, and any
            // duplicate two trainees made entering at the same moment.
            $examples->reject(fn (Event $event): bool => in_array($event->id, $kept, true))->each->delete();

            return static::examples()->orderBy('name')->get();
        });

        app(TrainingExampleMembers::class)->refresh($by);

        return $examples->each->refresh();
    }

    /**
     * The example the practice members are checked in to: the copy of the
     * latest real event of all.
     */
    public static function main(): ?Event
    {
        $latest = Event::withoutGlobalScope(TrainingExampleScope::class)
            ->where('is_training_example', false)
            ->excludingPrivateRentals()
            ->whereDate('event_date', '<=', today()->addDays(30))
            ->orderByDesc('id')
            ->first();

        return $latest ? static::examples()->where('event_type_id', $latest->event_type_id)->first() : null;
    }

    /**
     * Every example event, past the scope that hides them.
     *
     * @return Builder<Event>
     */
    public static function examples(): Builder
    {
        return Event::withoutGlobalScope(TrainingExampleScope::class)->where('is_training_example', true);
    }

    /**
     * The latest real event of each event type (no type counts as one),
     * leaving out events made for a private rental and a repeat run's far
     * future dates.
     *
     * @return Collection<int, Event>
     */
    private function sources(): Collection
    {
        $real = fn (): Builder => Event::withoutGlobalScope(TrainingExampleScope::class)
            ->where('is_training_example', false)
            ->excludingPrivateRentals();

        $latestIds = $real()
            ->whereDate('event_date', '<=', today()->addDays(30))
            ->select('event_type_id', DB::raw('MAX(id) as latest_id'))
            ->groupBy('event_type_id')
            ->pluck('latest_id');

        return $real()->with(['addOns', 'priceBands'])->whereIn('id', $latestIds)->get();
    }

    private function copy(Event $source, Event $example, User $by): void
    {
        $startsAt = now()->subMinutes(self::STARTED_MINUTES_AGO)->startOfMinute();
        $endsAt = now()->addHours(self::ENDS_IN_HOURS)->startOfMinute();

        $example->forceFill([
            'name' => __('Practice: :name', ['name' => $source->name]),
            'event_type_id' => $source->event_type_id,
            'event_date' => today()->toDateString(),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'checkin_closes_at' => $endsAt,
            'comp_list_due_at' => null,
            'entry_fee' => $source->entry_fee,
            'comped_entry_fee' => $source->comped_entry_fee,
            'pool_fee' => $source->pool_fee,
            'subscriptions_apply' => $source->subscriptions_apply,
            'door_prepay_enabled' => false,
            'workday_voucher_amount' => null,
            'workday_min_hours' => null,
            'showrunner_id' => null,
            'host_id' => null,
            'notes' => null,
            'archived_at' => null,
            'is_training_example' => true,
            'created_by' => $example->created_by ?? $by->id,
        ])->save();

        $example->addOns()->sync($source->addOns->modelKeys());

        EventPriceBand::where('event_id', $example->id)->delete();
        $example->priceBands()->createMany($source->priceBands->map(fn ($band): array => $band->only(['name', 'price', 'sort_order']))->all());
    }
}
