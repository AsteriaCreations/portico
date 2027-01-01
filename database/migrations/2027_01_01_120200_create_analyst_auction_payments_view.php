<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Auction payments for the limited reporting account without the
     * reversal reason (staff free text) -- same reasoning as
     * create_analyst_private_rental_payments_view.
     */
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS analyst_auction_payments');
        DB::statement('CREATE VIEW analyst_auction_payments AS SELECT id, event_id, member_id, amount, transaction_fee, payment_method, register_shift_id, reverses_auction_payment_id, recorded_by, created_at FROM auction_payments');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS analyst_auction_payments');
    }
};
