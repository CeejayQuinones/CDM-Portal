<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purposes a student can pick when requesting documents, kept by the Registrar.
 * "Others" (the student types their own reason) is built in and is not stored here.
 * Requests keep the purpose as text, so editing or deleting a purpose never changes past requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_request_purposes', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // The two purposes that were fixed in code until now.
        $now = now();
        DB::table('document_request_purposes')->insert([
            ['name' => 'Scholarship', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Evaluation', 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_request_purposes');
    }
};
