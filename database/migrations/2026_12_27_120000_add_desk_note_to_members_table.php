<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A note the Check-In Desk shows whenever this member is picked. Its own
     * column, not hospitality_note or notes: those were written for managers,
     * and showing them to Door would expose text nobody meant Door to read.
     */
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('desk_note', 255)->nullable()->after('hospitality_note');
            $table->date('desk_note_until')->nullable()->after('desk_note');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn(['desk_note', 'desk_note_until']);
        });
    }
};
