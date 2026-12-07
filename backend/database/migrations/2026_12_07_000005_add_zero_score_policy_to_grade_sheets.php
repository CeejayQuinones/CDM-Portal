<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a score of 0 is treated on a grade sheet (chosen by the Professor in Sheet tools):
 * failed (default) = any 0 makes the result 5.00 FAILED; inc = a 0 marks INC and blocks submission;
 * normal = a 0 is an ordinary score.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grade_sheets', function (Blueprint $table): void {
            $table->string('zero_score_policy', 10)->default('failed');
        });
        Schema::table('grade_midterm_results', function (Blueprint $table): void {
            $table->string('remarks', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grade_midterm_results', function (Blueprint $table): void {
            $table->dropColumn('remarks');
        });
        Schema::table('grade_sheets', function (Blueprint $table): void {
            $table->dropColumn('zero_score_policy');
        });
    }
};
