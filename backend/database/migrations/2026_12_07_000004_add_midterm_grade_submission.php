<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Midterm grade submission: a separate track beside the final grade sheet lifecycle. Its snapshots
 * live in their own tables so final submissions, checksums and releases are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grade_sheets', function (Blueprint $table): void {
            // null (not submitted), submitted, approved, returned, published
            $table->string('midterm_status', 20)->nullable();
            $table->timestamp('midterm_submitted_at')->nullable();
            $table->foreignId('midterm_submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('midterm_reviewed_at')->nullable();
            $table->foreignId('midterm_reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('midterm_return_reason', 2000)->nullable();
            $table->timestamp('midterm_release_at')->nullable();
            $table->timestamp('midterm_published_at')->nullable();
            $table->foreignId('midterm_published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['midterm_status', 'midterm_release_at'], 'grade_sheets_midterm_release_idx');
        });

        Schema::create('grade_midterm_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grade_sheet_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->unsignedInteger('sheet_version');
            $table->json('configuration');
            $table->char('checksum', 64);
            $table->timestamps();
            $table->unique(['grade_sheet_id', 'attempt_number']);
        });

        Schema::create('grade_midterm_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grade_midterm_submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('enrollment_subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->string('student_number', 20);
            $table->string('student_name', 255);
            $table->decimal('midterm_grade', 5, 2);
            $table->decimal('grade_point', 5, 2)->nullable();
            $table->json('breakdown');
            $table->timestamps();
            $table->unique(['grade_midterm_submission_id', 'enrollment_subject_id'], 'grade_midterm_result_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('grade_midterm_submissions') && DB::table('grade_midterm_submissions')->exists()) {
            throw new RuntimeException('Midterm grade submissions exist; do not drop their records.');
        }
        Schema::dropIfExists('grade_midterm_results');
        Schema::dropIfExists('grade_midterm_submissions');
        Schema::table('grade_sheets', function (Blueprint $table): void {
            $table->dropIndex('grade_sheets_midterm_release_idx');
            $table->dropConstrainedForeignId('midterm_submitted_by');
            $table->dropConstrainedForeignId('midterm_reviewed_by');
            $table->dropConstrainedForeignId('midterm_published_by');
            $table->dropColumn(['midterm_status', 'midterm_submitted_at', 'midterm_reviewed_at', 'midterm_return_reason', 'midterm_release_at', 'midterm_published_at']);
        });
    }
};
