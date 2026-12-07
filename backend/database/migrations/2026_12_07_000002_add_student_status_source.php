<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records why a Student is Irregular when the portal set it automatically ('back_subjects').
 * Null means the status came from admission, enrollment or Registrar staff, and the portal
 * never switches it back on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->string('status_source', 24)->nullable()->after('student_status');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->dropColumn('status_source');
        });
    }
};
