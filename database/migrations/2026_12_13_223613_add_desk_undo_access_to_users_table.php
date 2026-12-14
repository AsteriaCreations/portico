<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-person Desk Undo reach (App\Enums\DeskPermission): whether a Door
     * login may undo like a Manager -- any member, any time tonight -- not at
     * all, with a Manager's desk PIN, or on its own. Every existing login
     * keeps "not allowed", so upgrading changes nothing. desk_undos gains who
     * approved an undo that needed a PIN.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('desk_undo_access', ['not_allowed', 'with_approval', 'allowed'])->default('not_allowed')->after('desk_comp_access');
        });

        Schema::table('desk_undos', function (Blueprint $table) {
            $table->foreignIdFor(User::class, 'approved_by')->nullable()->after('undone_by')->constrained('users');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('desk_undos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('desk_undo_access');
        });
    }
};
