<?php

use App\Models\Event;
use App\Models\Member;
use App\Models\RegisterShift;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * auction_payments: money taken at an auction checkout, append-only like
     * private_rental_payments. One row pays every lot a bidder won that
     * night; a reversal is a negative row pointing at the one it undoes.
     * amount includes the method's transaction_fee.
     *
     * auction_lots: what an event's auction offers. The winner and winning
     * bid are recorded from the bid sheet (silent) or as the lot sells
     * (live), and may be corrected until the lot is paid; auction_payment_id
     * is the payment that paid it, cleared again by a reversal.
     */
    public function up(): void
    {
        Schema::create('auction_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Event::class)->constrained();
            $table->foreignIdFor(Member::class)->constrained();
            $table->decimal('amount', 8, 2);
            $table->decimal('transaction_fee', 8, 2)->default(0);
            $table->string('payment_method', 30);
            $table->foreignIdFor(RegisterShift::class)->nullable()->constrained();
            $table->foreignId('reverses_auction_payment_id')->nullable()->constrained('auction_payments');
            $table->string('reason')->nullable();
            $table->foreignIdFor(User::class, 'recorded_by')->constrained('users');
            $table->timestamp('created_at')->nullable();

            $table->index(['register_shift_id', 'payment_method'], 'ix_auction_payments_shift_method');
        });

        Schema::create('auction_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Event::class)->constrained();
            $table->unsignedSmallInteger('lot_number');
            $table->string('title');
            $table->string('donor')->nullable();
            $table->enum('kind', ['silent', 'live'])->default('silent');
            $table->foreignIdFor(Member::class, 'winning_member_id')->nullable()->constrained('members');
            $table->decimal('winning_bid', 8, 2)->nullable();
            $table->foreignIdFor(User::class, 'winner_recorded_by')->nullable()->constrained('users');
            $table->dateTime('winner_recorded_at')->nullable();
            $table->foreignId('auction_payment_id')->nullable()->constrained('auction_payments');
            $table->timestamps();

            $table->unique(['event_id', 'lot_number'], 'ux_auction_lots_event_lot');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('auction_lots');
        Schema::dropIfExists('auction_payments');
    }
};
