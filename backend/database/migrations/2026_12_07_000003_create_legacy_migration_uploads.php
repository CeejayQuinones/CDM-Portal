<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Registrar-run MS Access/Excel migration: uploaded files, their column mapping and background job state. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_migration_uploads', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('entity', 20);
            $table->string('original_name', 255);
            $table->string('original_sha256', 64);
            $table->string('extension', 5);
            $table->string('storage_path', 255)->nullable(); // Encrypted file; removed once imported or discarded.
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedInteger('skipped_count')->nullable();
            $table->longText('scan')->nullable(); // Encrypted by the model: headers, samples and distinct values.
            $table->json('settings')->nullable();
            $table->string('state', 20)->default('uploaded');
            $table->string('error', 500)->nullable();
            $table->foreignId('batch_id')->nullable()->constrained('legacy_migration_batches')->nullOnDelete();
            $table->timestamps();
            $table->index(['state', 'id'], 'lmu_state_idx');
        });

        Schema::table('legacy_migration_batches', function (Blueprint $table): void {
            $table->string('job_state', 20)->nullable();
            $table->string('job_error', 500)->nullable();
            $table->foreignId('committed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('committed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('legacy_migration_batches')->whereNotNull('committed_by')->exists()) {
            throw new RuntimeException('Registrar commit history exists; do not drop its audit fields.');
        }
        Schema::table('legacy_migration_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('committed_by');
            $table->dropColumn(['job_state', 'job_error', 'committed_at']);
        });
        Schema::dropIfExists('legacy_migration_uploads');
    }
};
