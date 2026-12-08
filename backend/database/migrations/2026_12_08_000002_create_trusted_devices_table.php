<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phones trusted for fingerprint sign-in. The phone keeps a random device key in its secure storage
 * and releases it only after the fingerprint check; the server keeps just a SHA-256 hash of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('client', 16);
            $table->char('secret_hash', 64);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->dateTime('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at'], 'trusted_devices_user_active_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_devices');
    }
};
