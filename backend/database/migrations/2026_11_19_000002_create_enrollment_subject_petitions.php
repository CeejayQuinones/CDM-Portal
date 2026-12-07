<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_subject_petitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_period_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->text('reason')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['student_id', 'subject_id', 'enrollment_period_id'], 'enrollment_petition_once_per_term');
            $table->index(['enrollment_period_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_subject_petitions');
    }
};
