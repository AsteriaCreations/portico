<?php

use App\Models\MembershipSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comp and Desk Undo reach at the desk become one club-wide setting each
 * (membership_settings.desk_comp_access / desk_undo_access), set on
 * Membership Settings, instead of a choice on every Door login. What stays
 * per person is only a trusted login's "without a PIN" switch
 * (users.desk_comp_without_pin / desk_undo_without_pin).
 *
 * Nobody loses reach: a login on "Any reason" / "Allowed" gets its switch
 * on, and the club setting becomes "with a Manager's PIN" if any login had
 * that, otherwise the old default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_settings', function (Blueprint $table) {
            $table->string('desk_comp_access', 32)->default('door_allowed_only');
            $table->string('desk_undo_access', 32)->default('not_allowed');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('desk_comp_without_pin')->default(false)->after('role');
            $table->boolean('desk_undo_without_pin')->default(false)->after('desk_comp_without_pin');
        });

        DB::table('users')->where('desk_comp_access', 'any_reason')->update(['desk_comp_without_pin' => true]);
        DB::table('users')->where('desk_undo_access', 'allowed')->update(['desk_undo_without_pin' => true]);

        DB::table('membership_settings')->update([
            'desk_comp_access' => DB::table('users')->where('desk_comp_access', 'with_approval')->exists() ? 'with_approval' : 'door_allowed_only',
            'desk_undo_access' => DB::table('users')->where('desk_undo_access', 'with_approval')->exists() ? 'with_approval' : 'not_allowed',
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['desk_comp_access', 'desk_undo_access']);
        });

        MembershipSetting::forgetCurrent();
    }

    public function down(): void
    {
        $settings = DB::table('membership_settings')->first();

        Schema::table('users', function (Blueprint $table) {
            $table->enum('desk_comp_access', ['door_allowed_only', 'with_approval', 'any_reason'])->default('door_allowed_only')->after('role');
            $table->enum('desk_undo_access', ['not_allowed', 'with_approval', 'allowed'])->default('not_allowed')->after('desk_comp_access');
        });

        DB::table('users')->update([
            'desk_comp_access' => $settings?->desk_comp_access ?? 'door_allowed_only',
            'desk_undo_access' => $settings?->desk_undo_access ?? 'not_allowed',
        ]);
        DB::table('users')->where('desk_comp_without_pin', true)->update(['desk_comp_access' => 'any_reason']);
        DB::table('users')->where('desk_undo_without_pin', true)->update(['desk_undo_access' => 'allowed']);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['desk_comp_without_pin', 'desk_undo_without_pin']);
        });

        Schema::table('membership_settings', function (Blueprint $table) {
            $table->dropColumn(['desk_comp_access', 'desk_undo_access']);
        });

        MembershipSetting::forgetCurrent();
    }
};
