<?php

use App\Models\DeskUndo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The histories of a visit the Desk Undo screen voids (its refund and the
     * refund's reversal, its behavior notes, its payment method corrections)
     * outlive it: DeskUndoService moves each from the deleted visit to the
     * desk_undos row that voided it, so attendance_id may now be empty.
     */
    private const TABLES = ['payment_corrections', 'attendance_behavior_notes', 'payment_method_corrections'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            // The foreign key is dropped around the change: MySQL refuses to
            // modify a column a constraint uses.
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['attendance_id']);
            });

            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('attendance_id')->nullable()->change();
                $table->foreign('attendance_id')->references('id')->on('attendance');
                $table->foreignIdFor(DeskUndo::class)->nullable()->after('attendance_id')->constrained();
            });
        }
    }

    /**
     * Reverse the migrations. Fails while any row has been moved to a desk
     * undo, since it no longer has a visit to point at.
     */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('desk_undo_id');
                $table->dropForeign(['attendance_id']);
            });

            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('attendance_id')->nullable(false)->change();
                $table->foreign('attendance_id')->references('id')->on('attendance');
            });
        }
    }
};
