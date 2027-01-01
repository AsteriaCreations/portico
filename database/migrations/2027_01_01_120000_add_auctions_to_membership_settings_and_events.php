<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * auctions_enabled: a new capability (lots, winning bids and checkout for
     * an event's auction), so off until a club opts in on Feature Flags.
     * events.has_auction: which events run one (Admin+ on the event form).
     */
    public function up(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('auctions_enabled')->default(false)->after('private_rental_guests_allowed');
        });

        Schema::table('events', function (Blueprint $table) {
            $table->boolean('has_auction')->default(false)->after('door_prepay_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('has_auction');
        });

        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn('auctions_enabled');
        });
    }
};
