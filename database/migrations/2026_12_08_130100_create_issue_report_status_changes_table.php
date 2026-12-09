<?php

use App\Models\IssueReport;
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
        // Append-only: each Manager+ status change on a report or suggestion,
        // written only by IssueReportService::changeStatus(). A report's
        // current status is its latest row here (New when there is none),
        // never a column on issue_reports.
        Schema::create('issue_report_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(IssueReport::class)->constrained();
            $table->enum('status', ['new', 'considering', 'planned', 'done', 'not_doing']);
            $table->text('note')->nullable();
            $table->foreignIdFor(User::class, 'changed_by')->constrained('users');
            $table->timestamp('created_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issue_report_status_changes');
    }
};
