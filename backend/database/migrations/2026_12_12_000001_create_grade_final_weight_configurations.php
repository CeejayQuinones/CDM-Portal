<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_final_weight_configurations', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->decimal('midterm_weight', 5, 2);
            $table->decimal('finals_weight', 5, 2);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        DB::table('grade_final_weight_configurations')->insert([
            'id' => 1,
            'midterm_weight' => 40,
            'finals_weight' => 60,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Drafts use the Registrar's initial policy; submitted snapshots stay unchanged.
        DB::table('grade_sheets')->whereIn('status', ['draft', 'returned'])
            ->where(function ($query) {
                $query->where('midterm_weight', '!=', 40)->orWhere('finals_weight', '!=', 60);
            })
            ->update([
                'midterm_weight' => 40,
                'finals_weight' => 60,
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_final_weight_configurations');
    }
};
