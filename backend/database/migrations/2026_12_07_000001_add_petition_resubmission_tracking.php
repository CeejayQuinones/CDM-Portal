<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A declined or withdrawn petition can be sent again in the same term. The row is reused
 * (one petition per student, subject and term), so it records when it was last submitted and
 * how many times it was sent again. Every earlier decision stays in the enrollment audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollment_subject_petitions', function (Blueprint $table): void {
            $table->timestamp('submitted_at')->nullable()->after('reason');
            $table->unsignedSmallInteger('resubmissions')->default(0)->after('submitted_at');
        });
        DB::table('enrollment_subject_petitions')->whereNull('submitted_at')->update(['submitted_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        if (DB::table('enrollment_subject_petitions')->where('status', 'withdrawn')->exists()) {
            throw new RuntimeException('Withdrawn petitions exist; the previous release cannot show them. Approve a data-preserving rollback plan first.');
        }
        Schema::table('enrollment_subject_petitions', function (Blueprint $table): void {
            $table->dropColumn(['submitted_at', 'resubmissions']);
        });
    }
};
