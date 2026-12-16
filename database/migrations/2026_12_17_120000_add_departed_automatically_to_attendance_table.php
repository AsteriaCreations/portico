<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks a departure stamped by events:depart-ended rather than recorded
     * by staff, so the Analytics length of stay can leave it out: it says
     * when the event ended, not when the person left. Any other change to
     * departed_at clears it (Attendance::booted()).
     *
     * Earlier auto-departs weren't marked. The command stamped the event's
     * end, or the arrival when that was later, so a departure at exactly one
     * of those, to the second, is taken to be one: staff recording a
     * departure at that very second is unlikely.
     */
    public function up(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            $table->boolean('departed_automatically')->default(false)->after('departed_at');
        });

        DB::table('attendance')
            ->whereNotNull('departed_at')
            ->where(fn ($stamped) => $stamped
                ->whereColumn('departed_at', 'checked_in_at')
                ->orWhereExists(fn ($event) => $event->selectRaw('1')
                    ->from('events')
                    ->whereColumn('events.id', 'attendance.event_id')
                    ->whereColumn('events.ends_at', 'attendance.departed_at')))
            ->update(['departed_automatically' => true]);

        $this->recreateView(add: true);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->recreateView(add: false);

        Schema::table('attendance', function (Blueprint $table) {
            $table->dropColumn('departed_automatically');
        });
    }

    /**
     * analyst_attendance keeps the columns it has now (read from it, so a
     * column an earlier migration added is never lost) and its training
     * filter, gaining or dropping the new column.
     */
    private function recreateView(bool $add): void
    {
        $columns = collect(Schema::getColumnListing('analyst_attendance'))
            ->reject(fn (string $column): bool => $column === 'departed_automatically')
            ->when($add, fn ($columns) => $columns->push('departed_automatically'))
            ->implode(', ');

        DB::statement('DROP VIEW IF EXISTS analyst_attendance');
        DB::statement("CREATE VIEW analyst_attendance AS SELECT {$columns} FROM attendance WHERE is_training_example = 0");
    }
};
