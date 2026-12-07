<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Document Type can require the hard copy from every current Student. Each Student requirement
 * records where it came from, so turning the setting off clears only the requirements it created
 * and never one a Registrar set for a specific Student.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            $table->boolean('physical_copy_required')->default(false)->after('student_uploadable');
        });
        Schema::table('student_documents', function (Blueprint $table): void {
            $table->string('physical_copy_requirement_source', 20)->nullable()->after('physical_copy_status');
            $table->index(['document_type_id', 'physical_copy_requirement_source', 'physical_copy_status'], 'student_documents_hard_copy_source_index');
        });
        // Every requirement that exists today was set by staff for that Student.
        DB::table('student_documents')->where('physical_copy_status', '!=', 'not_required')
            ->update(['physical_copy_requirement_source' => 'registrar']);
    }

    public function down(): void
    {
        Schema::table('student_documents', function (Blueprint $table): void {
            $table->dropIndex('student_documents_hard_copy_source_index');
            $table->dropColumn('physical_copy_requirement_source');
        });
        Schema::table('document_types', function (Blueprint $table): void {
            $table->dropColumn('physical_copy_required');
        });
    }
};
