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
        // Lets an event's own showrunner approve a desk comp with their PIN
        // (User::canApproveCompAt()). A brand-new capability, so off: an
        // upgrade changes nothing until an Admin turns it on.
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('showrunner_comp_approval_enabled')->default(false)->after('showrunner_comp_requests_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn('showrunner_comp_approval_enabled');
        });
    }
};
