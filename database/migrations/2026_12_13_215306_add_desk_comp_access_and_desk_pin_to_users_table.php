<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const VIEW_COLUMNS = 'id, member_id, event_id, checked_in_by, checked_in_at, departed_at, entry_fee, entry_coverage, entry_covered_by, voucher_coverage, amount_paid, payment_method, comp_reason_id, register_shift_id, prepaid_ahead, created_at, updated_at, price_band_id, price_band_name';

    /**
     * Per-person comp access at the desk (App\Enums\DeskCompAccess), a
     * Manager+'s hashed desk PIN for approving another login's comp, and who
     * approved a visit's comp. Every existing login keeps door-allowed
     * reasons only, so upgrading changes nothing. analyst_attendance is
     * dropped around the attendance change, since adding a foreign key
     * rebuilds the table on SQLite, and recreated with the new column.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('desk_comp_access', ['door_allowed_only', 'with_approval', 'any_reason'])->default('door_allowed_only')->after('role');
            $table->string('desk_pin')->nullable()->after('password');
        });

        DB::statement('DROP VIEW IF EXISTS analyst_attendance');

        Schema::table('attendance', function (Blueprint $table) {
            $table->foreignIdFor(User::class, 'comp_approved_by')->nullable()->after('comp_reason_id')->constrained('users');
        });

        DB::statement('CREATE VIEW analyst_attendance AS SELECT '.self::VIEW_COLUMNS.', comp_approved_by FROM attendance');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS analyst_attendance');

        Schema::table('attendance', function (Blueprint $table) {
            $table->dropConstrainedForeignId('comp_approved_by');
        });

        DB::statement('CREATE VIEW analyst_attendance AS SELECT '.self::VIEW_COLUMNS.' FROM attendance');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['desk_comp_access', 'desk_pin']);
        });
    }
};
