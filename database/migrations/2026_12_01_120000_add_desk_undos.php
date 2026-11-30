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
     * Run the migrations.
     */
    public function up(): void
    {
        // Append-only record of each activity undone on the Desk Undo screen
        // (DeskUndoService): what it was, the money it moved back, a snapshot
        // of the row it undid, who and why. `kind` lists every kind the
        // screen will offer, so later slices don't have to widen the enum.
        Schema::create('desk_undos', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Member::class)->constrained();
            $table->foreignIdFor(Event::class)->nullable()->constrained();
            $table->foreignIdFor(RegisterShift::class)->nullable()->constrained();
            $table->enum('kind', ['refund', 'check_in', 'subscription', 'day_pass', 'departure']);
            $table->decimal('amount', 8, 2)->default(0);
            $table->string('payment_method', 30)->nullable();
            $table->json('snapshot');
            $table->string('reason', 255);
            $table->foreignIdFor(User::class, 'undone_by')->constrained('users');
            $table->timestamp('created_at')->nullable();
        });

        // Undoing a desk refund is a new correction that points at the refund
        // it reverses, so neither row is ever edited.
        Schema::table('payment_corrections', function (Blueprint $table) {
            $table->foreignId('reverses_payment_correction_id')->nullable()->after('subscription_id')->constrained('payment_corrections');
        });

        Schema::table('membership_settings', function (Blueprint $table) {
            $table->boolean('desk_undo_enabled')->default(false)->after('desk_refunds_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn('desk_undo_enabled');
        });

        Schema::table('payment_corrections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reverses_payment_correction_id');
        });

        Schema::dropIfExists('desk_undos');
    }
};
