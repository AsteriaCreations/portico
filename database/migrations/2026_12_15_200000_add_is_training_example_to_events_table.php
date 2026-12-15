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
        // The Check-In Desk's training mode practises on "Practice: ..."
        // copies of recent events (TrainingExampleEvents), hidden from every
        // other query by TrainingExampleScope. Nothing is ever checked in to
        // one: training mode saves nothing.
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('is_training_example')->default(false)->index()->after('subscriptions_apply');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['is_training_example']);
            $table->dropColumn('is_training_example');
        });
    }
};
