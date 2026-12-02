<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const VIEW_COLUMNS = 'id, member_id, event_id, checked_in_by, checked_in_at, departed_at, entry_fee, entry_coverage, entry_covered_by, voucher_coverage, amount_paid, payment_method, comp_reason_id, register_shift_id, prepaid_ahead, created_at, updated_at';

    /**
     * Price tiers: an event with any is priced only from them (the patron
     * picks one, the desk must choose), never from events.entry_fee. Each
     * visit keeps the tier it was sold at, by id and by name, so renaming or
     * deleting a tier later never rewrites history; entry_fee already keeps
     * the price. analyst_attendance (create_analyst_views) is dropped around
     * the change, since adding a foreign key rebuilds the table on SQLite,
     * and recreated with the two new columns.
     */
    public function up(): void
    {
        Schema::create('event_price_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('price', 8, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['event_id', 'name']);
        });

        DB::statement('DROP VIEW IF EXISTS analyst_attendance');

        Schema::table('attendance', function (Blueprint $table) {
            $table->foreignId('price_band_id')->nullable()->after('entry_fee')->constrained('event_price_bands')->nullOnDelete();
            $table->string('price_band_name', 60)->nullable()->after('price_band_id');
        });

        DB::statement('CREATE VIEW analyst_attendance AS SELECT '.self::VIEW_COLUMNS.', price_band_id, price_band_name FROM attendance');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS analyst_attendance');

        Schema::table('attendance', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_band_id');
            $table->dropColumn('price_band_name');
        });

        DB::statement('CREATE VIEW analyst_attendance AS SELECT '.self::VIEW_COLUMNS.' FROM attendance');

        Schema::dropIfExists('event_price_bands');
    }
};
