<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // How many visits a member needs before tonight's to register a
        // guest. Null means no minimum, which is what the desk always did,
        // so upgrading changes nothing. See Member::hasVisitsToSponsorGuests().
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('min_visits_before_guests')->nullable()->after('max_guests_per_night');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn('min_visits_before_guests');
        });
    }
};
