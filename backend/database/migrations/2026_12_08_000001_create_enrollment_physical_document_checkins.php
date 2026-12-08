<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First-time applicants hand in their original documents on a Registrar schedule before they can
 * become Students. Sessions are the schedules; check-ins are each applicant's place on one, the
 * originals received and the cabinet slot they were filed in (staff-only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_physical_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('period_id')->constrained('enrollment_periods')->restrictOnDelete();
            $table->string('title', 120);
            $table->date('scheduled_date');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('venue', 160);
            $table->text('instructions')->nullable();
            $table->json('document_type_ids');
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['period_id', 'scheduled_date']);
        });

        Schema::create('enrollment_physical_checkins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('enrollment_applications')->cascadeOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('enrollment_physical_sessions')->restrictOnDelete();
            $table->json('received_document_type_ids');
            $table->foreignId('cabinet_slot_id')->nullable()->constrained('cabinet_slots')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['session_id', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_physical_checkins');
        Schema::dropIfExists('enrollment_physical_sessions');
    }
};
