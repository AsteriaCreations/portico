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
        // Whether events:archive-ended archives events that ended more than
        // auto_archive_events_after_days ago. Off by default: a new
        // capability. The wait leaves the event's tabs writable for late
        // corrections and comp approvals before archiving locks them.
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('auto_archive_events')->default(false)->after('auto_depart_at_event_end');
            $table->unsignedSmallInteger('auto_archive_events_after_days')->default(30)->after('auto_archive_events');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn(['auto_archive_events', 'auto_archive_events_after_days']);
        });
    }
};
