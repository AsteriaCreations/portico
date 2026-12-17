<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A price tier offered only to members who arrived at one of these
     * events (e.g. a training night that unlocks a tier on a later event).
     * A tier with no rows here is open to everyone, so every existing tier
     * keeps working. See docs/BLUEPRINT.md "Price tiers".
     */
    public function up(): void
    {
        Schema::create('event_price_band_qualifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_price_band_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['event_price_band_id', 'event_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('event_price_band_qualifiers');
    }
};
