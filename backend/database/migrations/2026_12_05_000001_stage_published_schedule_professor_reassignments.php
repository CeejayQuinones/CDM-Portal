<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('section_subjects', function (Blueprint $table): void {
            $table->foreignId('pending_professor_id')->nullable()->constrained('professors')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('section_subjects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pending_professor_id');
        });
    }
};
