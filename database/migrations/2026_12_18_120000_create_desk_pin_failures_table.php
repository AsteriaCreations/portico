<?php

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only: every desk PIN approval refused for a wrong PIN, or
     * while that approver is locked out (DeskApprovalService), so Analytics
     * can show who is having PINs guessed at the desk. The wrong-try count
     * that drives the lockout itself stays in the cache; this is only the
     * record of it.
     */
    public function up(): void
    {
        Schema::create('desk_pin_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(User::class, 'approver_id')->constrained('users');
            $table->foreignIdFor(User::class, 'attempted_by')->nullable()->constrained('users');
            $table->enum('purpose', ['comp', 'desk_undo']);
            $table->foreignIdFor(Event::class)->nullable()->constrained();
            $table->enum('outcome', ['wrong_pin', 'lockout', 'while_locked']);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('desk_pin_failures');
    }
};
