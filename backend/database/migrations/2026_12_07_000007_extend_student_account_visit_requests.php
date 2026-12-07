<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Account recovery visits: the matched Student record (staff see whether the email can be
 * corrected), the reason a visit was declined (shown to the requester), and the email the
 * Registrar applied when resolving it. Status gains 'expired' for requests left unhandled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_account_visit_requests', function (Blueprint $table): void {
            $table->foreignId('student_id')->nullable()->after('student_number')->constrained('students')->nullOnDelete();
            $table->text('decline_reason')->nullable()->after('scheduled_time');
            $table->string('corrected_email', 255)->nullable()->after('decline_reason');
            $table->index(['student_number', 'status'], 'sav_student_status_index');
            $table->index(['status', 'scheduled_date'], 'sav_status_scheduled_index');
        });

        // Link existing requests to their Student record where the number matches.
        DB::statement('UPDATE student_account_visit_requests SET student_id = (SELECT students.id FROM students WHERE students.student_number = student_account_visit_requests.student_number) WHERE student_id IS NULL');
    }

    public function down(): void
    {
        Schema::table('student_account_visit_requests', function (Blueprint $table): void {
            $table->dropIndex('sav_student_status_index');
            $table->dropIndex('sav_status_scheduled_index');
            $table->dropConstrainedForeignId('student_id');
            $table->dropColumn(['decline_reason', 'corrected_email']);
        });
    }
};
