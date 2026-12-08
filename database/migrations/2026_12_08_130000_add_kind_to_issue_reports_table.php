<?php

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
        // A report is either a desk "Report a problem" or a "Suggest an
        // improvement" from the user menu. Every row written before this
        // column existed was a problem, so that is the default.
        Schema::table('issue_reports', function (Blueprint $table) {
            $table->enum('kind', ['problem', 'suggestion'])->default('problem')->after('page');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('issue_reports', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
