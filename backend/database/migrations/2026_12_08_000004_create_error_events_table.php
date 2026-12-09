<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Built-in error monitoring: one row per kind of error (same fingerprint), counted each time it
 * happens. Messages are scrubbed of e-mail addresses, numbers and tokens before they are stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_events', function (Blueprint $table): void {
            $table->id();
            $table->char('fingerprint', 40)->unique();
            $table->string('source', 16);
            $table->string('kind', 190);
            $table->string('message', 1000);
            $table->string('location', 255)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->text('trace')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedInteger('affected_users')->default(0);
            $table->json('recent_user_ids')->nullable();
            // A default is required on MySQL set up without explicit_defaults_for_timestamp
            // (e.g. Laragon), which rejects a second NOT NULL timestamp that has none.
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['resolved_at', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_events');
    }
};
