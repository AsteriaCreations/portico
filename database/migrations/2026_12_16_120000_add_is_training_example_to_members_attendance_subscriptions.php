<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Check-In Desk's training mode practises on made-up members
     * (TrainingExampleMembers), some already checked in to the practice
     * events and one with a subscription, so the roster's icons show. They
     * are hidden from every query by TrainingExampleScope, and the analyst
     * views leave them out too.
     */
    public function up(): void
    {
        foreach (['members', 'attendance', 'subscriptions'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->boolean('is_training_example')->default(false)->index();
            });
        }

        $this->recreateViews(' WHERE is_training_example = 0');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->recreateViews('');

        foreach (['members', 'attendance', 'subscriptions'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropIndex(['is_training_example']);
                $table->dropColumn('is_training_example');
            });
        }
    }

    /**
     * Each view keeps the columns it has now (read from it, so a column an
     * earlier migration added is never lost) and gains or drops the filter.
     */
    private function recreateViews(string $where): void
    {
        foreach (['analyst_members' => 'members', 'analyst_attendance' => 'attendance'] as $view => $table) {
            $columns = implode(', ', Schema::getColumnListing($view));

            DB::statement("DROP VIEW IF EXISTS {$view}");
            DB::statement("CREATE VIEW {$view} AS SELECT {$columns} FROM {$table}{$where}");
        }
    }
};
