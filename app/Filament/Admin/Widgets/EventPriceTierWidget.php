<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\Role;
use App\Filament\Concerns\RefreshesAfterVisitRemoval;
use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\MembershipSetting;
use App\Support\Cents;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How many visits this event has at each price tier: prepaid and still
 * expected, arrived, and the total, with who may pick each tier (anyone, or
 * those who attended its qualifying events). Every current tier is listed,
 * sold or not; a visit sold at a tier since deleted is counted under the
 * name it was sold at (attendance.price_band_name). Renders nothing on an
 * event without tiers.
 */
class EventPriceTierWidget extends Widget
{
    use RefreshesAfterVisitRemoval;

    protected string $view = 'filament.admin.widgets.event-price-tier-widget';

    // Not lazy: see ShowrunnerPayoutWidget's own comment on why.
    protected static bool $isLazy = false;

    // Full width: the "Who can pick it" column names whole events, and
    // beside the page's other footer widgets (often empty) it wrapped into
    // a narrow column with half the page blank.
    protected int|string|array $columnSpan = 'full';

    public ?Event $record = null;

    public static function canView(): bool
    {
        return auth()->user()?->role->atLeast(Role::Manager) ?? false;
    }

    /**
     * @return Collection<int, array{name: string, price: string, who: string, expected: int, arrived: int, total: int}>|null
     */
    public function getLineItems(): ?Collection
    {
        if ($this->record === null) {
            return null;
        }

        $bands = $this->record->priceBands()->with('qualifyingEvents')->get();

        $counts = DB::table('attendance')
            ->where('event_id', $this->record->id)
            ->where('is_training_example', false)
            ->whereNotNull('price_band_name')
            ->groupBy('price_band_id', 'price_band_name')
            ->selectRaw('price_band_id, price_band_name, SUM(CASE WHEN checked_in_at IS NULL THEN 1 ELSE 0 END) as expected, SUM(CASE WHEN checked_in_at IS NULL THEN 0 ELSE 1 END) as arrived')
            ->get();

        if ($bands->isEmpty() && $counts->isEmpty()) {
            return null;
        }

        $line = fn (string $name, string $price, string $who, int $expected, int $arrived): array => [
            'name' => $name,
            'price' => $price,
            'who' => $who,
            'expected' => $expected,
            'arrived' => $arrived,
            'total' => $expected + $arrived,
        ];

        $current = $bands->map(function (EventPriceBand $band) use ($counts, $line): array {
            $sold = $counts->where('price_band_id', $band->id);

            return $line(
                $band->name,
                MembershipSetting::formatMoney(Cents::toFloat(Cents::of($band->price))),
                $band->qualifyingEvents->isEmpty()
                    ? __('Anyone')
                    : __('Attended :events', ['events' => $band->qualifyingEvents->sortBy('event_date')->map(fn (Event $event): string => $event->label())->join(', ', ' '.__('or').' ')]),
                (int) $sold->sum('expected'),
                (int) $sold->sum('arrived'),
            );
        });

        // Visits whose tier was deleted after the sale: price_band_id went
        // NULL, and the name they were sold at stands in.
        $deleted = $counts->whereNull('price_band_id')
            ->groupBy('price_band_name')
            ->map(fn (Collection $rows, string $name): array => $line($name, '—', __('Tier deleted'), (int) $rows->sum('expected'), (int) $rows->sum('arrived')))
            ->values();

        return $current->concat($deleted)->values();
    }
}
