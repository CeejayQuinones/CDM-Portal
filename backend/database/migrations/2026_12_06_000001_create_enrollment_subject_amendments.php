<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_subject_amendments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enrollment_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('petition_id')->constrained('enrollment_subject_petitions')->restrictOnDelete();
            $table->foreignId('section_subject_id')->constrained()->restrictOnDelete();
            $table->string('action', 12);
            $table->text('reason');
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->timestamps();
            $table->index(['enrollment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('enrollment_subject_amendments')->exists()) {
            throw new RuntimeException('Enrollment amendments exist; export and approve a rollback plan before removing their audit history.');
        }
        Schema::dropIfExists('enrollment_subject_amendments');
    }
};
