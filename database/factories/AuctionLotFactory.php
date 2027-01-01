<?php

namespace Database\Factories;

use App\Enums\AuctionLotKind;
use App\Models\AuctionLot;
use App\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An unsold silent-auction lot on its own event. Winners are recorded
 * through AuctionService, never by the factory.
 *
 * @extends Factory<AuctionLot>
 */
class AuctionLotFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory()->state(['has_auction' => true]),
            'lot_number' => fake()->unique()->numberBetween(1, 30000),
            'title' => fake()->words(3, true),
            'donor' => null,
            'kind' => AuctionLotKind::Silent,
        ];
    }
}
