<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether subscriptions (Regular and every add-on's) cover this event.
     * Off for a special event that everyone pays for: a subscriber is priced
     * as if they had none. On by default, so every existing event keeps its
     * coverage.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('subscriptions_apply')->default(true)->after('door_prepay_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('subscriptions_apply');
        });
    }
};
