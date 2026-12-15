<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only log of who changed a staff login's role, per-person desk
     * access or Active switch, from what, to what, when. Written by
     * App\Observers\UserObserver on every save path, never by a form;
     * shown read-only on the user's page (Admin+). field is a plain string
     * (App\Enums\UserAccessField), not an enum column, so a desk setting
     * added later needs no widening migration. Values are as stored on
     * users (an enum's value, '1'/'0' for Active); old_value is null for an
     * account's creation.
     */
    public function up(): void
    {
        Schema::create('user_access_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(User::class)->constrained();
            $table->string('field', 40);
            $table->string('old_value', 40)->nullable();
            $table->string('new_value', 40)->nullable();
            $table->foreignIdFor(User::class, 'changed_by')->constrained('users');
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_access_changes');
    }
};
