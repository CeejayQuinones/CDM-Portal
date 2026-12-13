<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrar_activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('module', 80);
            $table->string('action', 120);
            $table->string('method', 8);
            $table->string('route_pattern', 255);
            $table->json('target')->nullable();
            $table->json('changed_fields')->nullable();
            $table->json('audit_events')->nullable();
            $table->unsignedSmallInteger('response_status');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('occurred_at');
            $table->index(['actor_user_id', 'occurred_at']);
            $table->index(['module', 'occurred_at']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrar_activity_logs');
    }
};
