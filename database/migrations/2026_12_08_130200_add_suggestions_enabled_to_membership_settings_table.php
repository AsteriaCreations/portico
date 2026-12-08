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
        // Whether every signed-in role gets "Suggest an improvement" in the
        // user menu. Off by default: a new capability, so upgrading changes
        // nothing until a club opts in.
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('suggestions_enabled')->default(false)->after('issue_reports_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn('suggestions_enabled');
        });
    }
};
