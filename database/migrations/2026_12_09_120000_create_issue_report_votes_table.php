<?php

use App\Models\IssueReport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A +1 on a suggestion from Volunteer+ staff on the Suggestions page,
     * one per person, never on their own. Taking it back deletes the row:
     * the votes are advice for whoever sets the status, not a record of
     * anything that happened.
     */
    public function up(): void
    {
        Schema::create('issue_report_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(IssueReport::class)->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['issue_report_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_report_votes');
    }
};
