<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollment_subject_petitions', function (Blueprint $table): void {
            $table->string('petition_type', 20)->default('opening')->after('enrollment_period_id');
            $table->string('failure_source_type', 24)->nullable()->after('petition_type');
            $table->unsignedBigInteger('failure_source_id')->nullable()->after('failure_source_type');
            $table->index(['petition_type', 'status'], 'enrollment_petition_type_status_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('enrollment_subject_petitions')->where('petition_type', 'retake')->exists()) {
            throw new RuntimeException('Retake petitions exist; approve a data-preserving rollback plan first.');
        }
        Schema::table('enrollment_subject_petitions', function (Blueprint $table): void {
            $table->dropIndex('enrollment_petition_type_status_idx');
            $table->dropColumn(['petition_type', 'failure_source_type', 'failure_source_id']);
        });
    }
};
